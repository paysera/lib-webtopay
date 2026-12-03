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

class WebToPay_WebClientTlsTest extends TestCase {

    const KEY_LIST = '{"keys":[]}';

    /**
     * @var array|null
     */
    private static $server;

    public function testStreamRefusesACertificateItDoesNotTrust() {
        $this->assertRefused(new WebToPay_WebClientTlsTest_Client(null, false), $this->getUri('127.0.0.1'));
    }

    public function testStreamAcceptsACertificateFromTheConfiguredCaFile() {
        $server = $this->getServer();
        $client = new WebToPay_WebClientTlsTest_Client($server['certificate'], false);

        $this->assertSame(self::KEY_LIST, $client->getKeyMaterial($this->getUri('127.0.0.1')));
    }

    public function testStreamRefusesATrustedCertificateOfAnotherHost() {
        $server = $this->getServer();

        $this->assertRefused(
            new WebToPay_WebClientTlsTest_Client($server['certificate'], false),
            $this->getUri('localhost')
        );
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
        $server = $this->getServer();

        $this->assertRefused(
            new WebToPay_WebClientTlsTest_Client($server['certificate'], true),
            $this->getUri('localhost'),
            true
        );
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
     */
    private function assertRefused(WebToPay_WebClient $client, $uri, $byCurl = false) {
        try {
            $client->getKeyMaterial($uri);
        } catch (WebToPayException $exception) {
            $this->assertSame(WebToPayException::E_INVALID, $exception->getCode());
            $this->assertSame($byCurl, strpos($exception->getMessage(), $uri) !== false, $exception->getMessage());
            return;
        }
        $this->fail('Expected a refusal of ' . $uri);
    }

    /**
     * @param string $host
     *
     * @return string
     */
    private function getUri($host) {
        $server = $this->getServer();

        return 'https://' . $host . ':' . $server['port'] . '/download/callback-signing-keys.json';
    }

    /**
     * @return array
     */
    private function getServer() {
        if (self::$server === null) {
            self::$server = self::startServer();
        }

        return self::$server;
    }

    /**
     * @return array
     */
    private static function startServer() {
        $directory = sys_get_temp_dir() . '/wtp-tls-' . uniqid();
        mkdir($directory);
        $config = $directory . '/openssl.cnf';
        file_put_contents(
            $config,
            "[req]\ndistinguished_name = dn\n[dn]\n[server]\nsubjectAltName = IP:127.0.0.1\n"
        );
        $options = array('config' => $config, 'digest_alg' => 'sha256');
        $key = openssl_pkey_new($options + array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
        $request = openssl_csr_new(array('commonName' => '127.0.0.1'), $key, $options);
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
        register_shutdown_function(function () use ($process) {
            proc_terminate($process);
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
