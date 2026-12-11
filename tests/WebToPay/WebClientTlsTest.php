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

class WebToPay_WebClientTlsTest_ClientWithTwoBundles extends WebToPay_WebClientTlsTest_Client {

    public function getCaFileCandidates($withDefaultStore) {
        return array('/first-bundle.pem', '/second-bundle.pem');
    }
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
        $message = $this->assertRefused(new WebToPay_WebClientTlsTest_Client(null, false), $this->getUri('127.0.0.1'));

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

        $this->assertRefused(new WebToPay_WebClientTlsTest_Client(null, true), $this->getUri('127.0.0.1'), true);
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
            $this->getUri('127.0.0.1', 'example.test'),
            true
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
            'https://127.0.0.1:' . $this->getClosedPort() . '/download/callback-signing-keys.json',
            true
        );

        $this->assertSame(1, preg_match('#/first-bundle\.pem: #', $message), $message);
        $this->assertSame(0, preg_match('#second-bundle#', $message), $message);
    }

    public function testStreamTriesTheNextBundleAfterACertificateError() {
        $message = $this->assertRefused(
            new WebToPay_WebClientTlsTest_ClientWithTwoBundles(null, false),
            $this->getUri('127.0.0.1')
        );

        $this->assertSame(1, preg_match('#/second-bundle\.pem: #', $message), $message);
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

    /**
     * @param WebToPay_WebClient $client
     * @param string $uri
     * @param boolean $byCurl
     *
     * @return string
     */
    private function assertRefused(WebToPay_WebClient $client, $uri, $byCurl = false) {
        try {
            $client->getKeyMaterial($uri);
        } catch (WebToPayException $exception) {
            $this->assertSame(WebToPayException::E_INVALID, $exception->getCode());
            $this->assertSame($byCurl, strpos($exception->getMessage(), $uri) !== false, $exception->getMessage());
            $this->assertNotRegExpCompatible('#certificate: $#', $exception->getMessage());
            return $exception->getMessage();
        }
        $this->fail('Expected a refusal of ' . $uri);

        return '';
    }

    /**
     * @param string $pattern
     * @param string $text
     */
    private function assertNotRegExpCompatible($pattern, $text) {
        $this->assertSame(0, preg_match($pattern, $text), $text);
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
    private static function startServer($certificateName) {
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
        file_put_contents($directory . '/server.php', self::getServerScript());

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
        $port = (int) trim(fgets($pipes[1]));
        register_shutdown_function(function () use ($process, $pipes, $directory) {
            proc_terminate($process);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
            array_map('unlink', glob($directory . '/*'));
            rmdir($directory);
        });

        return array('port' => $port, 'certificate' => $directory . '/certificate.pem');
    }

    /**
     * @return string
     */
    private static function getServerScript() {
        return '<?php
$server = stream_socket_server(
    "ssl://127.0.0.1:0",
    $errno,
    $errstr,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create(array("ssl" => array("local_cert" => $argv[1])))
);
$name = stream_socket_get_name($server, false);
echo substr($name, strrpos($name, ":") + 1), "\n";
fflush(STDOUT);
while (true) {
    $client = @stream_socket_accept($server, 120);
    if ($client === false) {
        continue;
    }
    fread($client, 8192);
    fwrite($client, "HTTP/1.0 200 OK\r\nContent-Type: application/json\r\n\r\n" . ' . var_export(self::KEY_LIST, true) . ');
    fclose($client);
}
';
    }
}
