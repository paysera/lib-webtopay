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

    public function getResponsesWithStatus(): iterable
    {
        yield 'ok' => [
            'response' => "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n{\"keys\":[]}\n",
            'expected' => ['status' => 200, 'content' => '{"keys":[]}'],
        ];
        yield 'not found' => [
            'response' => "HTTP/1.1 404 Not Found\r\n\r\n<html>Not Found</html>",
            'expected' => ['status' => 404, 'content' => '<html>Not Found</html>'],
        ];
        yield 'server error over HTTP/1.0' => [
            'response' => "HTTP/1.0 503 Service Unavailable\r\n\r\n",
            'expected' => ['status' => 503, 'content' => ''],
        ];
        yield 'HTTP/2 status line without a reason' => [
            'response' => "HTTP/2 301\r\nLocation: https://example.com/\r\n\r\n",
            'expected' => ['status' => 301, 'content' => ''],
        ];
    }

    /**
     * @dataProvider getResponsesWithStatus
     *
     * @param array{status: int, content: string} $expected
     *
     * @throws WebToPayException
     */
    public function testGetWithStatus(string $response, array $expected)
    {
        $this->webClientMock->expects($this->once())
            ->method('openSocket')
            ->with('ssl://example.com', 443)
            ->willReturn('socket');

        $this->webClientMock->expects($this->once())
            ->method('getContentFromSocket')
            ->with('socket', "GET /keys.json HTTP/1.0\r\nHost: example.com\r\nConnection: Close\r\n\r\n")
            ->willReturn($response);

        $this->assertSame($expected, $this->webClientMock->getWithStatus('https://example.com/keys.json'));
    }

    public function getResponsesWithoutStatusLine(): iterable
    {
        yield 'no status line' => ['content' => "Content-Type: text/html\r\n\r\nContent"];
        yield 'status that is not three digits' => ['content' => "HTTP/1.1 OK\r\n\r\nContent"];
    }

    /**
     * @dataProvider getResponsesWithoutStatusLine
     */
    public function testGetWithStatus_ThrowsOnResponseWithoutStatusLine(string $content)
    {
        $this->webClientMock->expects($this->once())
            ->method('openSocket')
            ->willReturn('socket');

        $this->webClientMock->expects($this->once())
            ->method('getContentFromSocket')
            ->willReturn($content);

        $this->expectException(WebToPayException::class);
        $this->expectExceptionCode(WebToPayException::E_INVALID);
        $this->expectExceptionMessage('Cannot read the HTTP status from https://example.com');
        $this->webClientMock->getWithStatus('https://example.com');
    }
}
