<?php

use PHPUnit\Framework\TestCase;

class WebToPay_WebClientTlsTest_Client extends WebToPay_WebClient {

    /**
     * @var boolean
     */
    private $curl;

    /**
     * @param string|null $caFile
     * @param boolean $curl
     */
    public function __construct($caFile, $curl) {
        parent::__construct($caFile);
        $this->curl = $curl;
    }

    protected function usesCurl() {
        return $this->curl;
    }
}

class WebToPay_WebClientTlsTest_ClientWithoutCa extends WebToPay_WebClientTlsTest_Client {

    public function getCaFileCandidates($withDefaultStore) {
        return array();
    }
}

class WebToPay_WebClientTlsTest_ClientWithShortTimeout extends WebToPay_WebClientTlsTest_Client {
    const KEY_DOWNLOAD_TIMEOUT = 1;
}

class WebToPay_WebClientTlsTest_ClientWithShortGet extends WebToPay_WebClientTlsTest_Client {
    const GET_TIMEOUT = 1;
    const CONNECT_TIMEOUT = 1;
    const KEY_DOWNLOAD_TIMEOUT = 2;
}

class WebToPay_WebClientTlsTest_ClientWithTwoBundles extends WebToPay_WebClientTlsTest_Client {

    public $firstBundle = '/first-bundle.pem';

    public function getCaFileCandidates($withDefaultStore) {
        return array($this->firstBundle, $this->caFile === null ? '/second-bundle.pem' : $this->caFile);
    }
}

class WebToPay_WebClientTlsTest_ShortFallbackClient extends WebToPay_WebClientTlsTest_ClientWithTwoBundles {
    const KEY_DOWNLOAD_TIMEOUT = 1;
}

class WebToPay_WebClientTlsTest_ClientThatThrows extends WebToPay_WebClientTlsTest_Client {

    public function getSslOptions($host, $caFile = null) {
        throw new WebToPayException('context failed', WebToPayException::E_INVALID);
    }
}

class WebToPay_WebClientTlsTest extends TestCase {

    const KEY_LIST = '{"keys":[]}';

    /**
     * @var array
     */
    private static $servers = array();

    public function testStreamRefusesACertificateItDoesNotTrust() {
        $other = $this->getServer('example.test');
        $message = $this->assertRefused(
            new WebToPay_WebClientTlsTest_Client($other['certificate'], false),
            $this->getUri('127.0.0.1')
        );

        $this->assertSame(1, preg_match('#verify failed#i', $message), $message);
    }

    public function testStreamAttemptsLeaveTheErrorHandlerAsTheyFoundIt() {
        $handler = function () {
            return false;
        };
        set_error_handler($handler);
        try {
            $this->assertRefused(new WebToPay_WebClientTlsTest_Client(null, false), $this->getUri('127.0.0.1'));
            $current = set_error_handler(function () {
                return false;
            });
            restore_error_handler();
        } catch (Exception $exception) {
            restore_error_handler();
            throw $exception;
        }
        restore_error_handler();

        $this->assertSame($handler, $current);
    }

    public function testAThrowingStreamAttemptLeavesTheErrorHandlerAsItFoundIt() {
        $handler = function () {
            return false;
        };
        set_error_handler($handler);
        $client = new WebToPay_WebClientTlsTest_ClientThatThrows(null, false);
        try {
            $client->getKeyMaterial($this->getUri('127.0.0.1'));
            $message = '';
        } catch (WebToPayException $exception) {
            $message = $exception->getMessage();
        }
        $current = set_error_handler(function () {
            return false;
        });
        restore_error_handler();
        restore_error_handler();

        $this->assertSame('context failed', $message);
        $this->assertSame($handler, $current);
    }

    public function testStreamWithoutAnyCaBundleSaysSo() {
        $message = $this->assertRefused(
            new WebToPay_WebClientTlsTest_ClientWithoutCa(null, false),
            $this->getUri('127.0.0.1')
        );

        $this->assertNotSame(false, strpos($message, 'no CA bundle'), $message);
    }

    public function testStreamAcceptsACertificateFromTheConfiguredCaFile() {
        $server = $this->getServer();
        $client = new WebToPay_WebClientTlsTest_Client($server['certificate'], false);

        $this->assertSame(self::KEY_LIST, $client->getKeyMaterial($this->getUri('127.0.0.1')));
    }

    public function testStreamRefusesATrustedCertificateOfAnotherHost() {
        $server = $this->getServer('example.test');

        $message = $this->assertRefused(
            new WebToPay_WebClientTlsTest_Client($server['certificate'], false),
            $this->getUri('127.0.0.1', 'example.test')
        );

        $this->assertEachAttemptNamed($message, $server['certificate'], PHP_VERSION_ID >= 50600);
    }

    public function testCurlRefusesACertificateItDoesNotTrust() {
        $this->requireCurl();
        $other = $this->getServer('example.test');
        $message = $this->assertRefused(
            new WebToPay_WebClientTlsTest_Client($other['certificate'], true),
            $this->getUri('127.0.0.1')
        );
        $this->assertSame(1, preg_match('/certificate|self.signed|issuer/i', $message), $message);
    }

    public function testCurlAcceptsACertificateFromTheConfiguredCaFile() {
        $this->requireCurl();
        $server = $this->getServer();
        $client = new WebToPay_WebClientTlsTest_Client($server['certificate'], true);

        $this->assertSame(self::KEY_LIST, $client->getKeyMaterial($this->getUri('127.0.0.1')));
    }

    public function testCurlRefusesATrustedCertificateOfAnotherHost() {
        $this->requireCurl();
        $server = $this->getServer('example.test');

        $message = $this->assertRefused(
            new WebToPay_WebClientTlsTest_Client($server['certificate'], true),
            $this->getUri('127.0.0.1', 'example.test')
        );

        $this->assertEachAttemptNamed($message, $server['certificate'], true);
    }

    public function testStreamStopsAtAConnectionThatFailsBeforeTls() {
        $message = $this->assertRefused(
            new WebToPay_WebClientTlsTest_ClientWithTwoBundles(null, false),
            'https://127.0.0.1:' . $this->getClosedPort() . '/download/callback-signing-keys.json'
        );

        $this->assertSame(1, preg_match('#/first-bundle\.pem: #', $message), $message);
        $this->assertSame(0, preg_match('#second-bundle#', $message), $message);
    }

    public function testCurlStopsAtAConnectionThatFailsBeforeTls() {
        $this->requireCurl();
        $message = $this->assertRefused(
            new WebToPay_WebClientTlsTest_ClientWithTwoBundles(null, true),
            'https://127.0.0.1:' . $this->getClosedPort() . '/download/callback-signing-keys.json'
        );

        $this->assertSame(1, preg_match('#/first-bundle\.pem: #', $message), $message);
        $this->assertSame(0, preg_match('#second-bundle#', $message), $message);
    }

    public function testStreamTriesTheNextBundleAfterACertificateError() {
        $this->assertFallbackFromUntrustedBundle(false);
    }

    public function testCurlTriesTheNextBundleAfterACertificateError() {
        $this->requireCurl();
        $this->assertFallbackFromUntrustedBundle(true);
    }

    private function assertFallbackFromUntrustedBundle($curl) {
        $server = $this->getServer();
        $other = $this->getServer('example.test');
        $client = new WebToPay_WebClientTlsTest_ClientWithTwoBundles($server['certificate'], $curl);
        $client->firstBundle = $other['certificate'];

        $this->assertSame(self::KEY_LIST, $client->getKeyMaterial($this->getUri('127.0.0.1')));
    }

    public function testStreamTriesTheNextBundleAfterAnOpenBasedirWarning() {
        $server = $this->getServer();
        $script = 'error_reporting(E_ALL & ~E_DEPRECATED); require ' . var_export(dirname(dirname(__DIR__)) . '/src/includes.php', true) . ';
            class RestrictedClient extends WebToPay_WebClient {
                protected function usesCurl() { return false; }
                public function getCaFileCandidates($default) { return array("/restricted/bundle.pem", $this->caFile); }
            }
            if (!ini_set("open_basedir", dirname($argv[1])) && ini_get("open_basedir") !== dirname($argv[1])) exit(2);
            $client = new RestrictedClient($argv[1]);
            echo $client->getKeyMaterial($argv[2]);';
        $command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' '
            . escapeshellarg($server['certificate']) . ' ' . escapeshellarg($this->getUri('127.0.0.1'));
        exec($command . ' 2>&1', $lines, $exit);
        $this->assertSame(0, $exit, implode("\n", $lines));
        $this->assertSame(self::KEY_LIST, implode("\n", $lines));
    }

    public function testStreamCanUseASecondBundleAfterAnUnreadableFirstBundle() {
        $server = $this->getServer();
        $client = new WebToPay_WebClientTlsTest_ClientWithTwoBundles($server['certificate'], false);

        $this->assertSame(self::KEY_LIST, $client->getKeyMaterial($this->getUri('127.0.0.1')));
    }

    public function testCurlCanUseASecondBundleAfterAnUnreadableFirstBundle() {
        $this->requireCurl();
        $server = $this->getServer();
        $client = new WebToPay_WebClientTlsTest_ClientWithTwoBundles($server['certificate'], true);

        $this->assertSame(self::KEY_LIST, $client->getKeyMaterial($this->getUri('127.0.0.1')));
    }

    public function testQueryParametersAreAbsentFromTheConnectionError() {
        $client = new WebToPay_WebClient();
        try {
            $client->get('http://127.0.0.1:' . $this->getClosedPort() . '/answer', array('transaction' => 'private'));
            $this->fail('Expected a connection failure');
        } catch (WebToPayException $exception) {
            $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
            $this->assertFalse(strpos($exception->getMessage(), 'transaction'));
            $this->assertInstanceOf('Exception', $exception->getPrevious());
            $this->assertFalse(strpos($exception->getPrevious()->getMessage(), 'private'));
        }
    }

    public function testCurlReportsTheHttpStatus() {
        $this->requireCurl();
        $server = $this->getServer();
        $client = new WebToPay_WebClientTlsTest_Client($server['certificate'], true);
        try {
            $client->getKeyMaterial($this->getUri('127.0.0.1') . '?unavailable');
            $this->fail('Expected a service error');
        } catch (WebToPayException $exception) {
            $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
            $this->assertNotFalse(strpos($exception->getMessage(), 'HTTP 503'));
        }
    }

    public function testGetCanOutlastTheKeyDownloadDeadline() {
        $server = self::startServer('127.0.0.1', false);
        $client = new WebToPay_WebClientTlsTest_ClientWithShortTimeout(null, false);

        $this->assertSame('..........', $client->get('http://127.0.0.1:' . $server['port'] . '/slow'));
    }

    public function testGetRefusesHttpErrorsAndShortBodiesWithoutRepeatingTheRequest() {
        $server = self::startServer('127.0.0.1', false);
        $client = new WebToPay_WebClient();
        foreach (array('/temporary', '/short') as $path) {
            try {
                $client->get('http://127.0.0.1:' . $server['port'] . $path);
                $this->fail('Expected an HTTP error');
            } catch (WebToPayException $exception) {
                $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
            }
        }
    }

    public function testGetRetainsTlsWarningsWithoutTheQuery() {
        if (PHP_VERSION_ID < 50600) {
            $this->markTestSkipped('PHP streams do not verify ordinary GET certificates by default before PHP 5.6');
        }
        $client = new WebToPay_WebClient();
        try {
            $client->get($this->getUri('127.0.0.1'), array('msg' => 'private'));
            $this->fail('Expected a certificate failure');
        } catch (WebToPayException $exception) {
            $message = $exception->getPrevious()->getMessage();
            $this->assertNotFalse(strpos($exception->getMessage(), 'Cannot connect'));
            $this->assertNotFalse(stripos($message, 'verify failed'), $message);
            $this->assertFalse(strpos($message, 'private'));
        }
    }

    public function testStreamRetriesOnlyTransientKeyFailuresOnce() {
        $this->assertKeyRetryPolicy(false);
    }

    public function testCurlRetriesOnlyTransientKeyFailuresOnce() {
        $this->requireCurl();
        $this->assertKeyRetryPolicy(true);
    }

    private function assertKeyRetryPolicy($curl) {
        $server = self::startServer('127.0.0.1');
        $client = new WebToPay_WebClientTlsTest_Client($server['certificate'], $curl);
        $base = 'https://127.0.0.1:' . $server['port'];
        $this->assertSame(self::KEY_LIST, $client->getKeyMaterial($base . '/temporary'));
        $this->assertSame(self::KEY_LIST, $client->getKeyMaterial($base . '/reset'));
        foreach (array('/missing' => 404, '/twice' => 503) as $path => $status) {
            try {
                $client->getKeyMaterial($base . $path);
                $this->fail('Unexpected extra request');
            } catch (WebToPayException $exception) {
                $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
                $this->assertNotFalse(strpos($exception->getMessage(), 'HTTP ' . $status));
            }
        }
    }

    public function testGetStopsAtItsOwnDeadline() {
        $server = self::startServer('127.0.0.1', false);
        $client = new WebToPay_WebClientTlsTest_ClientWithShortGet(null, false);
        $start = microtime(true);
        try {
            $client->get('http://127.0.0.1:' . $server['port'] . '/silent');
            $this->fail('Expected a GET timeout');
        } catch (WebToPayException $exception) {
            $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
            $this->assertNotFalse(strpos($exception->getMessage(), 'timed out'));
            $this->assertLessThan(2.5, microtime(true) - $start);
        }
    }

    public function testStreamStopsOnASilentTlsHandshake() {
        $server = self::startServer('127.0.0.1', false);
        $client = new WebToPay_WebClientTlsTest_ClientWithShortTimeout($server['certificate'], false);
        $start = microtime(true);
        try {
            $client->getKeyMaterial('https://127.0.0.1:' . $server['port'] . '/keys');
            $this->fail('Expected a handshake timeout');
        } catch (WebToPayException $exception) {
            $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
            $this->assertNotNull($exception->getPrevious());
            $this->assertLessThan(2.5, microtime(true) - $start);
        }
    }

    public function testStreamStopsASlowResponseAtTheDownloadDeadline() {
        $this->assertSlowResponseTimesOut(false);
    }

    public function testCurlStopsASlowResponseAtTheDownloadDeadline() {
        $this->requireCurl();
        $this->assertSlowResponseTimesOut(true);
    }

    public function testStreamStopsWaitingForASilentBodyAtTheDownloadDeadline() {
        $this->assertSlowResponseTimesOut(false, '/silent');
    }

    public function testStreamReadTimeoutCanExceedTheConnectTimeout() {
        $this->assertSlowResponseTimesOut(false, '/silent', true);
    }

    public function testRetriesShareTheStreamDeadline() {
        $this->assertSlowResponseTimesOut(false, '/slow-retry');
    }

    public function testRetriesShareTheCurlDeadline() {
        $this->requireCurl();
        $this->assertSlowResponseTimesOut(true, '/slow-retry');
    }

    public function testStreamTimeoutRetainsThePreviousCertificateFailure() {
        $this->assertTimeoutIncludesCaError(false);
    }

    public function testCurlTimeoutRetainsThePreviousCertificateFailure() {
        $this->requireCurl();
        $this->assertTimeoutIncludesCaError(true);
    }

    private function assertTimeoutIncludesCaError($curl) {
        $server = self::startServer('127.0.0.1');
        $other = $this->getServer('example.test');
        $client = new WebToPay_WebClientTlsTest_ShortFallbackClient($server['certificate'], $curl);
        $client->firstBundle = $other['certificate'];
        try {
            $client->getKeyMaterial('https://127.0.0.1:' . $server['port'] . '/silent');
            $this->fail('Expected timeout after CA fallback');
        } catch (WebToPayException $exception) {
            $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
            $this->assertNotFalse(strpos($exception->getMessage(), 'timed out'), $exception->getMessage());
            $message = $exception->getPrevious()->getMessage();
            $this->assertNotFalse(strpos($message, $other['certificate']), $message);
            $this->assertNotFalse(strpos($message, 'deadline'), $message);
        }
    }

    private function assertSlowResponseTimesOut($curl, $path = '/slow', $longer = false) {
        $server = self::startServer('127.0.0.1');
        $client = $longer
            ? new WebToPay_WebClientTlsTest_ClientWithShortGet($server['certificate'], $curl)
            : new WebToPay_WebClientTlsTest_ClientWithShortTimeout($server['certificate'], $curl);
        $start = microtime(true);
        try {
            $client->getKeyMaterial('https://127.0.0.1:' . $server['port'] . $path);
            $this->fail('Expected a download timeout');
        } catch (WebToPayException $exception) {
            $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
            $this->assertNotFalse(strpos($exception->getMessage(), 'timed out'), $exception->getMessage());
            $this->assertNotNull($exception->getPrevious());
            $this->assertGreaterThan($longer ? 1.5 : 0.7, microtime(true) - $start);
            $this->assertLessThan($longer ? 2.8 : 2.5, microtime(true) - $start);
        }
    }

    /**
     * @return integer
     */
    private function getClosedPort() {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($server, false);
        fclose($server);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /**
     * @param string $message
     * @param string $caFile
     * @param boolean $withDefaultStore
     */
    private function assertEachAttemptNamed($message, $caFile, $withDefaultStore) {
        $this->assertSame(1, preg_match('#' . preg_quote($caFile, '#') . ': [^;]+#', $message), $message);
        if ($withDefaultStore) {
            $this->assertSame(1, preg_match('#; default store: [^;]+#', $message), $message);
        }
    }

    private function requireCurl() {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('The curl extension is not loaded');
        }
    }

    private function assertRefused(WebToPay_WebClient $client, $uri) {
        try {
            $client->getKeyMaterial($uri);
        } catch (WebToPayException $exception) {
            $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
            $this->assertSame('Cannot establish a verified connection to the signing key service', $exception->getMessage());
            $this->assertNotNull($exception->getPrevious());
            return $exception->getPrevious()->getMessage();
        }
        $this->fail('Expected a refusal of ' . $uri);

        return '';
    }

    /**
     * @param string $host
     * @param string $certificateName
     *
     * @return string
     */
    private function getUri($host, $certificateName = '127.0.0.1') {
        $server = $this->getServer($certificateName);

        return 'https://' . $host . ':' . $server['port'] . '/download/callback-signing-keys.json';
    }

    /**
     * @param string $certificateName
     *
     * @return array
     */
    private function getServer($certificateName = '127.0.0.1') {
        if (!isset(self::$servers[$certificateName])) {
            self::$servers[$certificateName] = self::startServer($certificateName);
        }

        return self::$servers[$certificateName];
    }

    /**
     * @param string $certificateName
     *
     * @return array
     */
    private static function startServer($certificateName, $tls = true) {
        $directory = sys_get_temp_dir() . '/wtp-tls-' . uniqid();
        mkdir($directory);
        $config = $directory . '/openssl.cnf';
        file_put_contents(
            $config,
            "[req]\ndistinguished_name = dn\n[dn]\n[server]\nsubjectAltName = "
                . (filter_var($certificateName, FILTER_VALIDATE_IP) !== false ? 'IP:' : 'DNS:') . $certificateName . "\n"
        );
        $options = array('config' => $config, 'digest_alg' => 'sha256');
        $key = openssl_pkey_new($options + array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
        $request = openssl_csr_new(array('commonName' => $certificateName), $key, $options);
        $certificate = openssl_csr_sign($request, null, $key, 2, $options + array('x509_extensions' => 'server'));
        openssl_x509_export($certificate, $certificatePem);
        openssl_pkey_export($key, $keyPem, null, $options);
        file_put_contents($directory . '/certificate.pem', $certificatePem);
        file_put_contents($directory . '/server.pem', $certificatePem . $keyPem);
        file_put_contents($directory . '/server.php', self::getServerScript($tls));

        $process = proc_open(
            'exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($directory . '/server.php') . ' '
                . escapeshellarg($directory . '/server.pem'),
            array(
                0 => array('pipe', 'r'),
                1 => array('pipe', 'w'),
                2 => array('file', $directory . '/server.log', 'a'),
            ),
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start the local HTTP server');
        }
        $port = (int) trim((string) fgets($pipes[1]));
        register_shutdown_function(function () use ($process, $pipes, $directory) {
            proc_terminate($process);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
            array_map('unlink', glob($directory . '/*'));
            rmdir($directory);
        });

        if ($port <= 0) {
            throw new RuntimeException('Cannot start the local HTTP server: ' . file_get_contents($directory . '/server.log'));
        }
        return array('port' => $port, 'certificate' => $directory . '/certificate.pem');
    }

    /**
     * @return string
     */
    private static function getServerScript($tls) {
        return '<?php
$server = stream_socket_server(
    "' . ($tls ? 'ssl' : 'tcp') . '://127.0.0.1:0",
    $errno,
    $errstr,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create(array("ssl" => array("local_cert" => $argv[1])))
);
$name = stream_socket_get_name($server, false);
echo substr($name, strrpos($name, ":") + 1), "\n";
fflush(STDOUT);
$counts = array();
$stop = time() + 180;
while (time() < $stop) {
    $client = @stream_socket_accept($server, 30);
    if ($client === false) {
        continue;
    }
    stream_set_timeout($client, 5);
    $request = fread($client, 8192);
    $path = strtok(substr($request, 4), " ");
    $count = $counts[$path] = isset($counts[$path]) ? $counts[$path] + 1 : 1;
    if (strpos($request, "GET ") !== 0) {
        sleep(3);
    } elseif ($path === "/temporary" && $count === 1) {
        fwrite($client, "HTTP/1.0 502 Bad Gateway\r\n\r\n");
    } elseif ($path === "/missing" && $count === 1) {
        fwrite($client, "HTTP/1.0 404 Not Found\r\n\r\n");
    } elseif ($path === "/reset" && $count === 1) {
        fclose($client);
        continue;
    } elseif ($path === "/short") {
        fwrite($client, "HTTP/1.0 200 OK\r\nContent-Length: 10\r\n\r\nOK");
    } elseif ($path === "/slow-retry") {
        usleep(650000);
        @fwrite($client, $count === 1 ? "HTTP/1.0 502 Bad Gateway\r\n\r\n" : "HTTP/1.0 200 OK\r\n\r\nOK");
    } elseif (($path === "/twice" && $count <= 2) || strpos($request, "?unavailable") !== false) {
        fwrite($client, "HTTP/1.0 503 Service Unavailable\r\n\r\n");
    } elseif (strpos($request, "GET /silent ") === 0) {
        fwrite($client, "HTTP/1.0 200 OK\r\n\r\n");
        sleep(3);
    } elseif (strpos($request, "GET /slow ") === 0) {
        fwrite($client, "HTTP/1.0 200 OK\r\n\r\n");
        for ($i = 0; $i < 10; $i++) {
            usleep(200000);
            if (!@fwrite($client, ".")) {
                break;
            }
        }
    } else {
        fwrite($client, "HTTP/1.0 200 OK\r\nContent-Type: application/json\r\n\r\n" . ' . var_export(self::KEY_LIST, true) . ');
    }
    fclose($client);
}
';
    }
}
