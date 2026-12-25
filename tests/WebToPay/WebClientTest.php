<?php

use PHPUnit\Framework\TestCase;

class WebToPay_WebClientTest extends TestCase {

    public function testKeyMaterialConnectionsVerifyThePeer() {
        $client = new WebToPay_WebClient();

        $options = $client->getSslOptions('www.paysera.com', '/etc/ssl/certs/ca-certificates.crt');

        $this->assertTrue($options['verify_peer']);
        $this->assertTrue($options['verify_peer_name']);
        $this->assertSame('www.paysera.com', $options['peer_name']);
        $this->assertFalse($options['allow_self_signed']);
        $this->assertSame('/etc/ssl/certs/ca-certificates.crt', $options['cafile']);
        if (PHP_VERSION_ID < 50600) {
            $this->assertSame('www.paysera.com', $options['CN_match']);
        }
    }

    public function testCaFileCandidatesPutTheConfiguredFileFirstAndTheDefaultStoreNext() {
        $client = new WebToPay_WebClient('/srv/ca/paysera.pem');

        $withDefaultStore = $client->getCaFileCandidates(true);
        $withoutDefaultStore = $client->getCaFileCandidates(false);

        $this->assertSame(array('/srv/ca/paysera.pem', null), array_slice($withDefaultStore, 0, 2));
        $this->assertSame('/srv/ca/paysera.pem', $withoutDefaultStore[0]);
        $this->assertFalse(in_array(null, $withoutDefaultStore, true));
    }

    public function testEmptyCaFileMeansNoCaFile() {
        $client = new WebToPay_WebClient('');

        $this->assertSame(null, current($client->getCaFileCandidates(true)));
        $this->assertFalse(in_array('', $client->getCaFileCandidates(false), true));
    }

    public function testCurlKeyMaterialRequestsVerifyThePeerAndTheHost() {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('The curl extension is not loaded');
        }
        $client = new WebToPay_WebClient();

        $options = $client->getCurlOptions('https://www.paysera.com/download/callback-signing-keys.json');

        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
    }

    public function testKeyMaterialOverPlainHttpIsRefused() {
        $client = new WebToPay_WebClient();
        foreach (array('http://www.paysera.com/download/callback-signing-keys.json', 'www.paysera.com/download/public.key') as $uri) {
            try {
                $client->getKeyMaterial($uri);
                $this->fail('Expected a refusal of ' . $uri);
            } catch (WebToPay_Exception_Configuration $exception) {
                $this->assertNotFalse(strpos($exception->getMessage(), 'https'));
            }
        }
    }

    public function testKeyMaterialIsTheBodyOfA200Answer() {
        $client = new WebToPay_WebClient();

        $this->assertSame(
            '{"keys":[]}',
            $client->parseKeyMaterialResponse("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n{\"keys\":[]}\n", 'u')
        );
    }

    public function testKeyMaterialFromAnyOtherAnswerIsRefused() {
        $client = new WebToPay_WebClient();
        $answers = array(
            "HTTP/1.1 503 Service Unavailable\r\n\r\n{\"keys\":[]}",
            "HTTP/1.1 404 Not Found\r\n\r\n<html></html>",
            "HTTP/1.1 301 Moved Permanently\r\nLocation: http://www.paysera.com/\r\n\r\n",
            "HTTP/1.1 2000 OK\r\n\r\n{}",
            '',
            false,
        );
        foreach ($answers as $answer) {
            try {
                $client->parseKeyMaterialResponse($answer, 'u');
                $this->fail('Expected a refusal of ' . var_export($answer, true));
            } catch (WebToPayException $exception) {
                $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
                if (preg_match('#^HTTP/1\.1 (\d{3}) #', (string) $answer, $matches)) {
                    $this->assertNotFalse(strpos($exception->getMessage(), 'HTTP ' . $matches[1]));
                }
            }
        }
    }

    public function testACompleteLookingListFromAShortResponseIsRefused() {
        $client = new WebToPay_WebClient();
        try {
            $client->parseKeyMaterialResponse("HTTP/1.1 200 OK\r\nContent-Length: 42\r\n\r\n{\"keys\":[]}", 'u');
            $this->fail('Expected a truncated response error');
        } catch (WebToPayException $exception) {
            $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
            $this->assertNotFalse(strpos($exception->getMessage(), 'Incomplete response'));
        }
    }
}
