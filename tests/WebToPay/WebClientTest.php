<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class WebToPay_WebClientTest extends TestCase
{
    protected WebToPay_WebClient $webClientMock;

    public function setUp(): void
    {
        $this->webClientMock = $this->getMockBuilder(WebToPay_WebClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['openSocket', 'getContentFromSocket'])
            ->getMock();
    }

    public function testGet_NoSocket()
    {
        $this->webClientMock->expects($this->once())
            ->method('openSocket')
            ->with('ssl://example.com', 443)
            ->willReturn(false);

        $this->expectException(WebToPayException::class);
        $this->expectExceptionMessage('Cannot connect to https://example.com?param1=value1&param2=value2');
        $this->webClientMock->get('https://example.com', ['param1' => 'value1', 'param2' => 'value2']);
    }

    public function getDataForTestingGet(): iterable
    {
        yield 'not secure' => [
            'uri' => '',
            'host' => '',
            'host prefix' => '',
            'port' => 80,
            'scheme' => 'http',
        ];

        yield 'secure' => [
            'uri' => 'https://example.com',
            'host' => 'example.com',
            'host prefix' => 'ssl://',
            'port' => 443,
            'scheme' => 'https',
        ];
    }

    /**
     * @dataProvider getDataForTestingGet
     *
     * @throws WebToPayException
     */
    public function testGet(string $uri, string $host, string $hostPrefix, int $port, string $scheme)
    {
        $this->webClientMock->expects($this->once())
            ->method('openSocket')
            ->with($hostPrefix . $host, $port)
            ->willReturn('socket');

        $this->webClientMock->expects($this->once())
            ->method('getContentFromSocket')
            ->with(
                'socket',
                "GET ?param1=value1&param2=value2 HTTP/1.0\r\nHost: {$host}\r\nConnection: Close\r\n\r\n"
            )
            ->willReturn("HTTP/1.1 200 OK\r\n\r\nContent");

        $this->assertEquals(
            'Content',
            $this->webClientMock->get($uri, ['param1' => 'value1', 'param2' => 'value2'])
        );
    }

    public function testGet_UppercaseHttpsSchemeUsesTls()
    {
        $this->webClientMock->expects($this->once())
            ->method('openSocket')
            ->with('ssl://example.com', 443)
            ->willReturn('socket');

        $this->webClientMock->expects($this->once())
            ->method('getContentFromSocket')
            ->willReturn("HTTP/1.1 200 OK\r\n\r\nContent");

        $this->assertEquals('Content', $this->webClientMock->get('HTTPS://example.com/key'));
    }

    public function getHttpsKeyUrisAndOkResponses(): iterable
    {
        $ok = "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\n\r\nKEY\n";
        yield 'lowercase' => ['https://www.paysera.com/download/public.key', $ok];
        yield 'uppercase' => ['HTTPS://www.paysera.com/download/public.key', $ok];
        yield 'mixed case' => ['HtTpS://www.paysera.com/download/public.key', $ok];
        yield 'HTTP/2 status line' => ['https://www.paysera.com/download/public.key', "HTTP/2 200\r\n\r\nKEY"];
        yield 'status line without a reason' => ['https://www.paysera.com/download/public.key', "HTTP/1.1 200\r\n\r\nKEY"];
    }

    /**
     * @dataProvider getHttpsKeyUrisAndOkResponses
     */
    public function testGetKeyMaterial_DownloadsOverTls(string $uri, string $response)
    {
        $this->webClientMock->expects($this->once())
            ->method('openSocket')
            ->with('ssl://www.paysera.com', 443)
            ->willReturn('socket');

        $this->webClientMock->expects($this->once())
            ->method('getContentFromSocket')
            ->with(
                'socket',
                "GET /download/public.key HTTP/1.0\r\nHost: www.paysera.com\r\nConnection: Close\r\n\r\n"
            )
            ->willReturn($response);

        $this->assertSame('KEY', $this->webClientMock->getKeyMaterial($uri));
    }

    public function getKeyUrisThatAreNotHttps(): iterable
    {
        yield 'http' => ['http://www.paysera.com/download/public.key'];
        yield 'uppercase http' => ['HTTP://www.paysera.com/download/public.key'];
        yield 'scheme-relative' => ['//www.paysera.com/download/public.key'];
        yield 'no scheme' => ['www.paysera.com/download/public.key'];
        yield 'https without host' => ['https:/download/public.key'];
        yield 'other scheme' => ['ftp://www.paysera.com/download/public.key'];
        yield 'empty' => [''];
        yield 'https with an empty host' => ['https:///download/public.key'];
        yield 'leading space' => [' https://www.paysera.com/download/public.key'];
    }

    /**
     * @dataProvider getKeyUrisThatAreNotHttps
     */
    public function testGetKeyMaterial_RefusesUriThatIsNotHttps(string $uri)
    {
        $this->webClientMock->expects($this->never())->method('openSocket');

        $this->expectException(WebToPay_Exception_Configuration::class);
        $this->expectExceptionMessage('Signing keys are downloaded only over https: ' . $uri);
        $this->webClientMock->getKeyMaterial($uri);
    }

    public function getResponsesThatAreNotHttp200(): iterable
    {
        yield 'not found' => ["HTTP/1.1 404 Not Found\r\n\r\n<html>Not found</html>", 'HTTP/1.1 404 Not Found'];
        yield 'redirect' => ["HTTP/1.1 301 Moved Permanently\r\nLocation: http://evil.test/\r\n\r\n", 'HTTP/1.1 301 Moved Permanently'];
        yield 'server error' => ["HTTP/1.0 500 Internal Server Error\r\n\r\nKEY", 'HTTP/1.0 500 Internal Server Error'];
        yield '200 as a later number' => ["HTTP/1.1 302 Found 200\r\n\r\nKEY", 'HTTP/1.1 302 Found 200'];
        yield 'no status line' => ["Content-Type: text/plain\r\n\r\nKEY", 'Content-Type: text/plain'];
    }

    /**
     * @dataProvider getResponsesThatAreNotHttp200
     */
    public function testGetKeyMaterial_RefusesResponseThatIsNotHttp200(string $response, string $statusLine)
    {
        $this->webClientMock->expects($this->once())
            ->method('openSocket')
            ->willReturn('socket');

        $this->webClientMock->expects($this->once())
            ->method('getContentFromSocket')
            ->willReturn($response);

        $this->expectException(WebToPayException::class);
        $this->expectExceptionCode(WebToPayException::E_SERVICE);
        $this->expectExceptionMessage(
            'https://www.paysera.com/download/public.key did not answer HTTP 200: ' . $statusLine
        );
        $this->webClientMock->getKeyMaterial('https://www.paysera.com/download/public.key');
    }

    public function getResponsesWithoutHeaderSeparator(): iterable
    {
        yield 'empty response' => ['content' => ''];
        yield 'truncated headers' => ['content' => "HTTP/1.1 200 OK\r\nContent-Type: text/xml"];
    }

    /**
     * @dataProvider getResponsesWithoutHeaderSeparator
     */
    public function testGet_ThrowsOnResponseWithoutHeaderSeparator(string $content)
    {
        $this->webClientMock->expects($this->once())
            ->method('openSocket')
            ->willReturn('socket');

        $this->webClientMock->expects($this->once())
            ->method('getContentFromSocket')
            ->willReturn($content);

        $this->expectException(WebToPayException::class);
        $this->expectExceptionCode(WebToPayException::E_INVALID);
        $this->expectExceptionMessage('Cannot read response from https://example.com');
        $this->webClientMock->get('https://example.com');
    }
}
