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
                $this->assertSame(WebToPayException::E_INVALID, $exception->getCode());
            }
        }
    }
}
