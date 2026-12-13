<?php

declare(strict_types=1);

namespace Camoo\Http\Curl\Infrastructure;

use BFunky\HttpParser\Entity\HttpField;
use Camoo\Http\Curl\Application\Query\CurlQueryInterface;
use Camoo\Http\Curl\Domain\Entity\Configuration;
use Camoo\Http\Curl\Domain\Entity\Stream;
use Camoo\Http\Curl\Domain\Entity\Uri;
use Camoo\Http\Curl\Domain\Exception\InvalidArgumentException;
use Camoo\Http\Curl\Domain\Header\HeaderResponseInterface;
use Camoo\Http\Curl\Domain\Request\RequestInterface;
use Camoo\Http\Curl\Domain\Trait\MessageTrait;
use Camoo\Http\Curl\Infrastructure\Exception\ClientException;
use Camoo\Http\Curl\Infrastructure\Query\CurlRequestQuery;
use JsonException;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

class Request implements RequestInterface
{
    use MessageTrait {
        MessageTrait::__clone as private cloneMessage;
    }

    private const GET = 'GET';

    private const POST = 'POST';

    private const PUT = 'PUT';

    private const PATCH = 'PATCH';

    private const HEAD = 'HEAD';

    private const ALLOWED_SCHEMES = ['http', 'https'];

    private ?string $requestTarget = null;

    private bool $hasExplicitBody = false;

    /** @var resource|null */
    private mixed $debugStreamHandle = null;

    public function __construct(
        private Configuration $config,
        private string|UriInterface $uri,
        private array $headers,
        private array $data,
        private string $method,
        private ?HeaderResponseInterface $headerResponse = null,
        private StreamInterface|string|null $body = null,
        private ?CurlQueryInterface $curlQuery = null
    ) {
        $this->curlQuery = $this->curlQuery ?? new CurlRequestQuery();
        $this->validateMethod($this->method);
        $this->ensureUri();
        $this->hasExplicitBody = $this->body !== null;
        if (is_string($this->body)) {
            $this->body = new Stream($this->body);
        }

        if ($this->headerResponse === null) {
            $this->headerResponse = new HeaderResponse('');
            $this->syncHeadersToHeaderResponse();
        }
    }

    public function __clone()
    {
        $this->cloneMessage();
        $this->debugStreamHandle = null;
    }

    public function __destruct()
    {
        $this->closeDebugStreamHandle();
    }

    public function getRequestTarget(): string
    {
        if ($this->requestTarget !== null) {
            return $this->requestTarget;
        }

        $target = $this->uri->getPath();
        if ($target === '') {
            $target = '/';
        }
        if ($this->uri->getQuery() !== '') {
            $target .= '?' . $this->uri->getQuery();
        }

        return $target;
    }

    public function withRequestTarget(string $requestTarget): self
    {
        if (preg_match('/[\s\x00-\x1F\x7F]/', $requestTarget) === 1) {
            throw new InvalidArgumentException(
                'Invalid request target provided; cannot contain whitespace or control characters'
            );
        }

        $new = clone $this;
        $new->requestTarget = $requestTarget;

        return $new;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function withMethod(string $method): self
    {
        $this->validateMethod($method);
        $new = clone $this;
        $new->method = strtoupper($method);

        return $new;
    }

    public function getUri(): UriInterface
    {
        return $this->uri;
    }

    public function withUri(UriInterface $uri, bool $preserveHost = false): self
    {
        $this->validateUriScheme($uri, true);

        if ((string)$uri === (string)$this->uri) {
            return $this;
        }

        $new = clone $this;
        $new->uri = $uri;

        if ($preserveHost && $this->hasHeader('Host') && $this->getHeaderLine('Host') !== '') {
            return $new;
        }

        $host = $uri->getHost();
        if ($host !== '') {
            if ($uri->getPort() !== null) {
                $host .= ':' . $uri->getPort();
            }

            return $new->withHeader('Host', $host);
        }

        return $new;
    }

    public function getRequestHandle(): CurlQueryInterface
    {
        if ($this->curlQuery instanceof CurlRequestQuery && $this->curlQuery->getRawHandle() === null) {
            $this->curlQuery = new CurlRequestQuery();
        }

        $this->setRequest();

        return $this->curlQuery;
    }

    protected function mapTypeHeader(string $type): array
    {
        if (str_contains($type, '/')) {
            return [
                'Accept' => $type,
                'Content-Type' => $type,
            ];
        }

        $typeMap = [
            'json' => 'application/json',
            'xml' => 'application/xml',
        ];
        if (!isset($typeMap[$type])) {
            throw new ClientException(sprintf('Unknown type alias \'%s\'.', $type));
        }

        return [
            'Accept' => $typeMap[$type],
            'Content-Type' => $typeMap[$type],
        ];
    }

    private function ensureUri(): void
    {
        if (!$this->uri instanceof UriInterface) {
            $this->uri = new Uri($this->uri);
        }

        $this->validateUriScheme($this->uri, true);

        if (!empty($this->data) && $this->method === self::GET) {
            $dataQuery = http_build_query($this->data);
            $existingQuery = $this->uri->getQuery();
            $query = $existingQuery !== '' ? $existingQuery . '&' . $dataQuery : $dataQuery;
            $this->uri = $this->uri->withQuery($query);
        }
    }

    private function setRequest(): void
    {
        $uri = $this->uri instanceof UriInterface ? $this->uri : new Uri($this->uri);
        $this->validateUriScheme($uri, false);

        $headers = $this->headers;
        $userAgent = $this->extractUserAgent($headers);

        $auth = null;
        if (array_key_exists('auth', $headers) && $this->isAuthOption($headers['auth'])) {
            $auth = $headers['auth'];
            unset($headers['auth']);
        }

        if (isset($headers['type']) && is_string($headers['type'])) {
            $newHeaders = $this->mapTypeHeader($headers['type']);
            unset($headers['type']);
            $headers = array_merge($headers, $newHeaders);
        }

        $isJson = false;
        $requestData = $this->data;
        $contentType = null;
        foreach ($headers as $k => $v) {
            if (strcasecmp((string)$k, 'content-type') === 0) {
                $contentType = is_array($v) ? implode(', ', $v) : (string)$v;
                break;
            }
        }

        $mediaType = null;
        if ($contentType !== null) {
            $parts = explode(';', $contentType);
            $mediaType = strtolower(trim($parts[0]));
        }

        $isJson = $mediaType === 'application/json' || ($mediaType !== null && str_ends_with($mediaType, '+json'));
        if ($mediaType === 'application/x-www-form-urlencoded') {
            $requestData = http_build_query($this->data);
        }

        $url = (string)$this->uri;
        if (!empty($headers)) {
            $curlHeaders = [];
            foreach ($headers as $key => $val) {
                $headerName = trim((string)$key);
                $this->assertValidHeaderName($headerName);
                foreach ((array)$val as $v) {
                    $headerValue = trim((string)$v);
                    $this->assertValidControlFreeValue($headerValue, sprintf('Header "%s"', $headerName));
                    $curlHeaders[] = $headerName . ': ' . $headerValue;
                }
            }
            $this->curlQuery->setOption(CURLOPT_HTTPHEADER, $curlHeaders);
        }

        $this->applyCurlProtocols();
        $this->applyCurlHttps();
        $this->curlQuery->setOption(CURLOPT_RETURNTRANSFER, 1);
        $this->curlQuery->setOption(CURLOPT_FOLLOWLOCATION, $this->config->getFollowRedirects());
        $this->curlQuery->setOption(CURLOPT_MAXREDIRS, $this->config->getMaxRedirects());
        $this->curlQuery->setOption(CURLOPT_UNRESTRICTED_AUTH, $this->config->getUnrestrictedAuth());
        $this->curlQuery->setOption(CURLOPT_USERAGENT, $userAgent);
        $this->curlQuery->setOption(CURLOPT_HEADER, true);
        $this->applyHttpAuth($auth);
        $this->curlQuery->setOption(CURLOPT_NOBODY, $this->method === self::HEAD);
        $this->curlQuery->setOption(CURLOPT_URL, $url);
        $this->addRequestData($this->method, $requestData, $isJson);
        $this->parseOptions();
    }

    private function applyHttpAuth(?array $auth): void
    {
        if (empty($auth)) {
            return;
        }
        $type = (string)($auth['type'] ?? '');
        if ($type === '') {
            $this->curlQuery->setOption(CURLOPT_HTTPAUTH, CURLAUTH_NONE);
        }
        $type = strtolower($type);
        if ($type === 'basic') {
            $this->curlQuery->setOption(CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        }
        if ($type === 'digest') {
            $this->curlQuery->setOption(CURLOPT_HTTPAUTH, CURLAUTH_DIGEST);
        }
        $username = (string)($auth['username'] ?? '');
        $password = (string)($auth['password'] ?? '');
        $this->assertValidControlFreeValue($username, 'Auth username');
        $this->assertValidControlFreeValue($password, 'Auth password');
        if (str_contains($username, ':')) {
            throw new InvalidArgumentException('Auth username must not contain a colon.');
        }
        $this->curlQuery->setOption(CURLOPT_USERPWD, $username . ':' . $password);
    }

    private function addRequestData(string $method, array|string $data, bool $isJson = false): void
    {
        $this->curlQuery->setOption(CURLOPT_CUSTOMREQUEST, $method);
        if ($method === self::POST) {
            $this->curlQuery->setOption(CURLOPT_POST, 1);
        }

        $bodyContent = $this->body instanceof StreamInterface ? (string)$this->body : '';
        $hasBody = $this->hasExplicitBody || $bodyContent !== '';

        if (!in_array($method, [self::POST, self::PUT, self::PATCH], true) && !$hasBody) {
            return;
        }
        $postData = $data;

        if ($isJson && !is_string($data)) {
            try {
                $postData = json_encode($data, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new ClientException(
                    'Unable to encode JSON request payload: ' . $exception->getMessage(),
                    0,
                    $exception
                );
            }
        }
        if ($hasBody) {
            $postData = $bodyContent;
        }

        $hasPayload = $hasBody
            || (is_string($postData) && $postData !== '')
            || (is_array($postData) && !empty($postData));

        if ($hasPayload) {
            $this->curlQuery->setOption(CURLOPT_POSTFIELDS, $postData);
        }
    }

    private function applyCurlProtocols(): void
    {
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $this->curlQuery->setOption((int)constant('CURLOPT_PROTOCOLS_STR'), 'http,https');
        } elseif (defined('CURLOPT_PROTOCOLS')) {
            $this->curlQuery->setOption(CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }

        if (defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            $this->curlQuery->setOption((int)constant('CURLOPT_REDIR_PROTOCOLS_STR'), 'http,https');
        } elseif (defined('CURLOPT_REDIR_PROTOCOLS')) {
            $this->curlQuery->setOption(CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }
    }

    private function applyCurlHttps(): void
    {
        $this->curlQuery->setOption(CURLOPT_SSL_VERIFYPEER, true);
        $this->curlQuery->setOption(CURLOPT_SSL_VERIFYHOST, 2);
        if (defined('CURL_SSLVERSION_TLSv1_2')) {
            $this->curlQuery->setOption(CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
        }
    }

    private function parseOptions(): void
    {
        $timeout = $this->config->getTimeout();
        $connectTimeout = $this->config->getConnectTimeout();
        if ($timeout > 0 && $connectTimeout > $timeout) {
            $connectTimeout = $timeout;
        }

        $this->curlQuery->setOption(CURLOPT_TIMEOUT, $timeout);
        if (defined('CURLOPT_CONNECTTIMEOUT')) {
            $this->curlQuery->setOption(CURLOPT_CONNECTTIMEOUT, $connectTimeout);
        }

        if ($this->config->getUsername() !== '' && $this->config->getPassword() !== '') {
            $this->curlQuery->setOption(CURLOPT_USERNAME, $this->config->getUsername());
            $this->curlQuery->setOption(CURLOPT_PASSWORD, $this->config->getPassword());
        }

        $referer = $this->config->getReferer();
        if ($referer !== null && $referer !== '') {
            $this->assertValidControlFreeValue($referer, 'Referer');
            $this->curlQuery->setOption(CURLOPT_REFERER, $referer);
        }

        $this->debug();
    }

    private function debug(): void
    {
        if (!$this->config->getDebug()) {
            return;
        }

        $this->closeDebugStreamHandle();
        $debugFile = $this->config->getDebugFile();
        $streamVerboseHandle = @fopen($debugFile, 'a');
        if (!is_resource($streamVerboseHandle)) {
            throw new ClientException(sprintf('Unable to open debug file "%s".', $debugFile));
        }

        $this->debugStreamHandle = $streamVerboseHandle;
        $this->curlQuery->setOption(CURLOPT_VERBOSE, true);
        $this->curlQuery->setOption(CURLOPT_STDERR, $streamVerboseHandle);
    }

    private function closeDebugStreamHandle(): void
    {
        if (is_resource($this->debugStreamHandle)) {
            fclose($this->debugStreamHandle);
        }
        $this->debugStreamHandle = null;
    }

    private function validateMethod(string $method): void
    {
        if (preg_match("/^[!#$%&'*+\-.^_`|~0-9A-Za-z]+$/", $method) !== 1) {
            throw new InvalidArgumentException('Method must be a valid non-empty HTTP token.');
        }
    }

    private function validateUriScheme(UriInterface $uri, bool $allowEmpty): void
    {
        $scheme = strtolower($uri->getScheme());
        if ($scheme === '') {
            if (!$allowEmpty) {
                throw new InvalidArgumentException('Request URI must specify an http or https scheme.');
            }

            return;
        }

        if (!in_array($scheme, self::ALLOWED_SCHEMES, true)) {
            throw new InvalidArgumentException(
                sprintf('Unsupported URI scheme "%s". Only http and https are allowed.', $scheme)
            );
        }
    }

    /** @param array<string|int, mixed> $headers */
    private function extractUserAgent(array &$headers): string
    {
        $userAgent = null;
        foreach ($headers as $key => $value) {
            if (strcasecmp((string)$key, 'user-agent') === 0) {
                $userAgent = is_array($value)
                    ? implode(', ', array_map('strval', $value))
                    : (string)$value;
                unset($headers[$key]);
            }
        }

        $resolved = $userAgent ?? $this->config->getUserAgent();
        $this->assertValidControlFreeValue($resolved, 'User-Agent');

        return $resolved;
    }

    private function isAuthOption(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }

        return $value === []
            || array_key_exists('type', $value)
            || array_key_exists('username', $value)
            || array_key_exists('password', $value);
    }

    private function assertValidControlFreeValue(string $value, string $label): void
    {
        if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException(sprintf('%s contains invalid control characters.', $label));
        }
    }

    private function syncHeadersToHeaderResponse(): void
    {
        $headers = $this->headers;
        if (isset($headers['type']) && is_string($headers['type'])) {
            $newHeaders = $this->mapTypeHeader($headers['type']);
            unset($headers['type']);
            $headers = array_merge($headers, $newHeaders);
        }

        foreach ($headers as $key => $value) {
            if ($key === 'auth' && $this->isAuthOption($value)) {
                continue;
            }
            $headerName = (string)$key;
            $this->assertValidHeaderName($headerName);
            foreach ((array)$value as $val) {
                $headerValue = (string)$val;
                $this->assertValidControlFreeValue($headerValue, sprintf('Header "%s"', $headerName));
                $this->headerResponse->withHeader(new HttpField($headerName, $headerValue));
            }
        }

        if (!$this->headerResponse->exists('Host') && $this->uri instanceof UriInterface && $this->uri->getHost() !== '') {
            $host = $this->uri->getHost();
            if ($this->uri->getPort() !== null) {
                $host .= ':' . $this->uri->getPort();
            }
            $this->headerResponse->withHeader(new HttpField('Host', $host));
        }
    }
}
