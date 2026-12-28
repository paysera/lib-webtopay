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

    public function testKeyDownloadUsesAShortConnectTimeout(): void
    {
        $this->webClientMock->expects($this->once())
            ->method('openSocket')
            ->with('ssl://example.com', 443, $this->anything(), $this->anything(), 5.0)
            ->willReturn('socket');
        $this->webClientMock->expects($this->once())
            ->method('getContentFromSocket')
            ->willReturn("HTTP/1.1 200 OK\r\n\r\nKEY");

        $this->assertSame('KEY', $this->webClientMock->getKeyMaterial('https://example.com/key'));
    }

    public function getUnfinishedKeyDownloads(): iterable
    {
        yield 'stalled server' => [0];
        yield 'slowly sending server' => [500];
    }

    /**
     * @dataProvider getUnfinishedKeyDownloads
     */
    public function testKeyDownloadStopsAtTheTotalLimit(int $bodyLength): void
    {
        $this->assertKeyDownloadTimesOut(...$this->connectToServer($bodyLength, 5000000));
    }

    public function testKeyDownloadStopsInsideATlsRecord(): void
    {
        $this->assertKeyDownloadTimesOut(...$this->connectToAServerThatStopsInsideATlsRecord());
    }

    public function testKeyDownloadLimitDoesNotReachALaterRequest(): void
    {
        [$stalledServer, $stalledSocket] = $this->connectToServer(0, 5000000);
        [$server, $socket] = $this->connectToServer(5, 0);
        $client = $this->createLimitedClient([$stalledSocket, $socket]);
        try {
            $client->getKeyMaterial('https://example.com/key');
            $this->fail('An unfinished download was accepted');
        } catch (WebToPayException $exception) {
            $this->assertSame('Key download timed out', $exception->getMessage());
        } finally {
            proc_terminate($stalledServer);
            proc_close($stalledServer);
        }

        $this->assertSame('xxxxx', $client->get('https://example.com/methods'));
        proc_close($server);
    }

    public function testKeyDownloadReadsAFinishedAnswer(): void
    {
        [$server, $socket] = $this->connectToServer(5, 0);
        $client = $this->getMockBuilder(WebToPay_WebClient::class)->onlyMethods(['openSocket'])->getMock();
        $client->method('openSocket')->willReturn($socket);

        $this->assertSame('xxxxx', $client->getKeyMaterial('https://example.com/key'));
        $this->assertFalse(is_resource($socket));
        proc_close($server);
    }

    private function assertKeyDownloadTimesOut($server, $socket): void
    {
        $startedAt = hrtime(true);
        try {
            $this->createLimitedClient([$socket])->getKeyMaterial('https://example.com/key');
            $this->fail('An unfinished download was accepted');
        } catch (WebToPayException $exception) {
            $this->assertSame('Key download timed out', $exception->getMessage());
            $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
            $this->assertLessThan(4, (hrtime(true) - $startedAt) / 1e9);
            $this->assertFalse(is_resource($socket));
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    private function createLimitedClient(array $sockets): WebToPay_WebClient
    {
        return new class ($sockets) extends WebToPay_WebClient {
            protected const KEY_DOWNLOAD_TIMEOUT = 0.3;

            private array $sockets;

            public function __construct(array $sockets)
            {
                $this->sockets = $sockets;
            }

            protected function openSocket(string $host, int $port, &$errno, &$errstr, float $timeout = 30)
            {
                return array_shift($this->sockets);
            }
        };
    }

    private function connectToServer(int $bodyLength, int $finalDelay): array
    {
        $script = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            echo stream_socket_get_name($server, false), "\n";
            $connection = stream_socket_accept($server, 10);
            fread($connection, 8192);
            fwrite($connection, "HTTP/1.1 200 OK\r\n\r\n");
            for ($i = 0; $i < (int) $argv[1]; $i++) {
                usleep(10000);
                if (@fwrite($connection, 'x') === false) {
                    exit;
                }
            }
            usleep((int) $argv[2]);
            PHP;
        $server = proc_open([PHP_BINARY, '-r', $script, (string) $bodyLength, (string) $finalDelay], [1 => ['pipe', 'w']], $pipes);

        return [$server, stream_socket_client('tcp://' . trim(fgets($pipes[1])))];
    }

    private function connectToAServerThatStopsInsideATlsRecord(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 1);
        openssl_x509_export($certificate, $certificatePem);
        openssl_pkey_export($key, $keyPem);
        $file = tempnam(sys_get_temp_dir(), 'webtopay-tls-');
        file_put_contents($file, $certificatePem . $keyPem);
        $script = <<<'PHP'
            $context = stream_context_create(['ssl' => ['local_cert' => $argv[1]]]);
            $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
            echo stream_socket_get_name($server, false), "\n";
            $known = array_map('readlink', array_filter(glob('/proc/self/fd/*'), 'is_link'));
            $connection = stream_socket_accept($server, 10);
            foreach (array_filter(glob('/proc/self/fd/*'), 'is_link') as $link) {
                if (strpos(readlink($link), 'socket:') === 0 && !in_array(readlink($link), $known, true)) {
                    $raw = fopen('php://fd/' . basename($link), 'wb');
                }
            }
            stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
            fread($connection, 8192);
            fwrite($connection, "HTTP/1.1 200 OK\r\n\r\n");
            fwrite($raw, "\x17\x03\x03\x01\x00part");
            sleep(5);
            PHP;
        $server = proc_open([PHP_BINARY, '-r', $script, $file], [1 => ['pipe', 'w']], $pipes);
        $address = trim(fgets($pipes[1]));
        $context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $socket = stream_socket_client('ssl://' . $address, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);
        unlink($file);
        $this->assertTrue(is_resource($socket));

        return [$server, $socket];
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
