<?php

declare(strict_types=1);

namespace Camoo\Http\Curl\Test\TestCase\Infrastructure;

use BFunky\HttpParser\Entity\HttpField;
use BFunky\HttpParser\Entity\HttpHeaderInterface;
use Camoo\Http\Curl\Domain\Header\HeaderResponseInterface;
use Camoo\Http\Curl\Infrastructure\HeaderResponse;
use Camoo\Http\Curl\Test\Fixture\CurlQueryMock;
use PHPUnit\Framework\TestCase;

class HeaderResponseTest extends TestCase
{
    public function testCanWithHeader(): void
    {
        $headerResponse = new HeaderResponse('');
        $result = $headerResponse->withHeader(new HttpField('phpunit', 'test'));
        $this->assertInstanceOf(HeaderResponseInterface::class, $result);
        $this->assertArrayHasKey('phpunit', $result->getHeaders());
        $this->assertNull($result->getHeader('foo'));
        $this->assertInstanceOf(HttpField::class, $result->getHeader('phpunit'));
        $this->assertNull($result->getHeaderLine('foo'));
        $this->assertSame('test', $result->getHeaderLine('phpunit'));
        $this->assertFalse($result->exists('foo'));
        $this->assertTrue($result->exists('phpunit'));
        $result->remove('phpunit');
        $this->assertFalse($result->exists('phpunit'));
    }

    public function testCanManageContent(): void
    {
        $curlMock = CurlQueryMock::create($this);
        $fixture = $curlMock->getFixture();
        $header = $fixture->getResponse();
        $headerResponse = new HeaderResponse($header);
        $this->assertEquals('1', $headerResponse->getContentLength());
        $this->assertSame('application/json; charset=UTF-8', $headerResponse->getContentType());
        $this->assertSame('camooCloud', $headerResponse->getServer());
        $this->assertEquals('200', $headerResponse->getCode());
        $this->assertSame('HTTP/2', $headerResponse->getProtocol());
        $this->assertSame('OK', $headerResponse->getMessage());
        $this->assertInstanceOf(HttpHeaderInterface::class, $headerResponse->getHeaderEntity());
        $this->assertCount(22, $headerResponse->getHeaders());
    }

    public function testCaseInsensitiveHeaders(): void
    {
        $raw = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 42\r\nServer: CustomServer\r\n\r\n";
        $headerResponse = new HeaderResponse($raw);

        $this->assertTrue($headerResponse->exists('content-type'));
        $this->assertTrue($headerResponse->exists('CONTENT-TYPE'));
        $this->assertSame('application/json', $headerResponse->getContentType());
        $this->assertSame('42', $headerResponse->getContentLength());
        $this->assertSame('CustomServer', $headerResponse->getServer());

        $this->assertNotNull($headerResponse->getHeader('content-type'));
        $this->assertSame('application/json', $headerResponse->getHeaderLine('content-type'));
        $this->assertSame('application/json', $headerResponse->getHeaderLine('Content-Type'));
        $header = $headerResponse->getHeader('Content-Type');
        $this->assertInstanceOf(HttpField::class, $header);
        $this->assertSame('application/json', $header->getValue());
        $this->assertArrayHasKey('Content-Type', $headerResponse->getHeaders());

        $headerResponse->remove('content-type');
        $this->assertFalse($headerResponse->exists('Content-Type'));
        $this->assertNull($headerResponse->getHeader('content-type'));
    }

    public function testWithHeaderNormalizesExistingCasing(): void
    {
        $raw = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n";
        $headerResponse = new HeaderResponse($raw);

        $headerResponse->withHeader(new HttpField('content-type', 'text/html'));
        $headers = $headerResponse->getHeaders();

        // Should not have both 'Content-Type' and 'content-type'
        $this->assertArrayHasKey('Content-Type', $headers);
        $this->assertArrayNotHasKey('content-type', $headers);
        $this->assertSame(['application/json', 'text/html'], $headers['Content-Type']);
    }

    public function testResponseWithoutReasonPhrase(): void
    {
        $raw = "HTTP/1.1 204\r\nContent-Type: text/plain\r\n\r\n";
        $headerResponse = new HeaderResponse($raw);

        $this->assertSame('204', $headerResponse->getCode());
        $this->assertSame('HTTP/1.1', $headerResponse->getProtocol());
        $this->assertSame('', $headerResponse->getMessage());
        $this->assertSame('text/plain', $headerResponse->getContentType());
    }

    public function testResponseHttp2WithoutReasonPhrase(): void
    {
        $raw = "HTTP/2 200\r\ncontent-type: application/json\r\n\r\n";
        $headerResponse = new HeaderResponse($raw);

        $this->assertSame('200', $headerResponse->getCode());
        $this->assertSame('HTTP/2', $headerResponse->getProtocol());
        $this->assertSame('', $headerResponse->getMessage());
        $this->assertSame('application/json', $headerResponse->getContentType());
    }

    public function testMultiBlockRedirectHeadersOnlyExposeFinalResponse(): void
    {
        $raw = "HTTP/1.1 302 Found\r\nLocation: /destination\r\nSet-Cookie: leaked=1\r\n\r\n"
            . "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n";
        $headerResponse = new HeaderResponse($raw);

        $this->assertSame('200', $headerResponse->getCode());
        $this->assertSame('OK', $headerResponse->getMessage());
        $this->assertSame('application/json', $headerResponse->getContentType());
        $this->assertFalse($headerResponse->exists('Location'));
        $this->assertFalse($headerResponse->exists('Set-Cookie'));
    }

    public function testContinueHeaderBlockIgnoredInFavorOfFinalResponse(): void
    {
        $raw = "HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 201 Created\r\nContent-Type: text/plain\r\n\r\n";
        $headerResponse = new HeaderResponse($raw);

        $this->assertSame('201', $headerResponse->getCode());
        $this->assertSame('Created', $headerResponse->getMessage());
        $this->assertSame('text/plain', $headerResponse->getContentType());
    }
}
