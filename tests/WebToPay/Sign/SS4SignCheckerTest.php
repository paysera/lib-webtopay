<?php

use PHPUnit\Framework\TestCase;

class WebToPay_Sign_SS4SignCheckerTest extends TestCase {

    /**
     * @var array
     */
    private static $rsaKeyPairs = array();

    /**
     * @param integer $bits
     *
     * @return array
     */
    public static function createRsaKeyPair($bits) {
        if (!isset(self::$rsaKeyPairs[$bits])) {
            $key = openssl_pkey_new(array('private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
            openssl_pkey_export($key, $privateKey);
            $details = openssl_pkey_get_details($key);
            self::$rsaKeyPairs[$bits] = array($privateKey, $details['key']);
        }

        return self::$rsaKeyPairs[$bits];
    }

    /**
     * @param string $privateKey
     * @param string $keyId
     * @param integer $algorithm
     *
     * @return array
     */
    public static function createSignedCallback($privateKey, $keyId, $algorithm = OPENSSL_ALGO_SHA256) {
        $util = new WebToPay_Util();
        $data = $util->encodeSafeUrlBase64('projectid=123&orderid=1&status=1&amount=100');
        openssl_sign($data, $signature, $privateKey, $algorithm);

        return array('data' => $data, 'ss4' => $util->encodeSafeUrlBase64($signature), 'ss4_kid' => $keyId);
    }

    /**
     * @param array $keys
     *
     * @return string
     */
    public static function createKeyList(array $keys) {
        return json_encode(array('keys' => $keys));
    }

    public function testValidRs256SignatureIsAccepted() {
        list($privateKey, $publicKey) = self::createRsaKeyPair(3072);

        $this->assertTrue(
            $this->createChecker(array(array('kid' => 'k1', 'alg' => 'RS256', 'public_key' => $publicKey)))
                ->checkSign(self::createSignedCallback($privateKey, 'k1'))
        );
    }

    public function testValidRs512SignatureIsAccepted() {
        list($privateKey, $publicKey) = self::createRsaKeyPair(3072);

        $this->assertTrue(
            $this->createChecker(array(array('kid' => 'k1', 'alg' => 'RS512', 'public_key' => $publicKey)))
                ->checkSign(self::createSignedCallback($privateKey, 'k1', OPENSSL_ALGO_SHA512))
        );
    }

    public function testValidEs256SignatureIsAcceptedWherePhpReportsTheCurve() {
        if (PHP_VERSION_ID < 70100) {
            $this->markTestSkipped('openssl_pkey_get_details reports the EC curve from PHP 7.1');
        }
        $key = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
        openssl_pkey_export($key, $privateKey);
        $details = openssl_pkey_get_details($key);

        $this->assertTrue(
            $this->createChecker(array(array('kid' => 'e1', 'alg' => 'ES256', 'public_key' => $details['key'])))
                ->checkSign(self::createSignedCallback($privateKey, 'e1'))
        );
    }

    public function testTamperedDataIsRefused() {
        list($privateKey, $publicKey) = self::createRsaKeyPair(3072);
        $callback = self::createSignedCallback($privateKey, 'k1');
        $util = new WebToPay_Util();
        $callback['data'] = $util->encodeSafeUrlBase64('projectid=123&orderid=1&status=1&amount=1');

        $this->assertFalse(
            $this->createChecker(array(array('kid' => 'k1', 'alg' => 'RS256', 'public_key' => $publicKey)))
                ->checkSign($callback)
        );
    }

    public function testSignatureOfAnotherKeyIsRefused() {
        list(, $publicKey) = self::createRsaKeyPair(3072);
        list($otherPrivateKey) = self::createRsaKeyPair(4096);

        $this->assertFalse(
            $this->createChecker(array(array('kid' => 'k1', 'alg' => 'RS256', 'public_key' => $publicKey)))
                ->checkSign(self::createSignedCallback($otherPrivateKey, 'k1'))
        );
    }

    public function testCallbackWithoutSs4IsRefused() {
        list($privateKey, $publicKey) = self::createRsaKeyPair(3072);
        $callback = self::createSignedCallback($privateKey, 'k1');
        unset($callback['ss4']);
        $callback['ss2'] = 'legacy';
        $checker = $this->createChecker(array(array('kid' => 'k1', 'alg' => 'RS256', 'public_key' => $publicKey)));

        $this->assertThrows('WebToPay_Exception_Callback', function () use ($checker, $callback) {
            $checker->checkSign($callback);
        });
    }

    public function testCallbackWithoutKeyIdIsRefused() {
        list($privateKey, $publicKey) = self::createRsaKeyPair(3072);
        $callback = self::createSignedCallback($privateKey, 'k1');
        unset($callback['ss4_kid']);
        $checker = $this->createChecker(array(array('kid' => 'k1', 'alg' => 'RS256', 'public_key' => $publicKey)));

        $this->assertThrows('WebToPay_Exception_Callback', function () use ($checker, $callback) {
            $checker->checkSign($callback);
        });
    }

    public function testUnknownKeyIdIsRefused() {
        list($privateKey, $publicKey) = self::createRsaKeyPair(3072);
        $callback = self::createSignedCallback($privateKey, 'k2');
        $checker = $this->createChecker(array(array('kid' => 'k1', 'alg' => 'RS256', 'public_key' => $publicKey)));

        $this->assertThrows('WebToPay_Exception_Callback', function () use ($checker, $callback) {
            $checker->checkSign($callback);
        });
    }

    public function testRsaKeyShorterThan3072BitsIsRefused() {
        list($privateKey, $publicKey) = self::createRsaKeyPair(2048);
        $callback = self::createSignedCallback($privateKey, 'k1');
        $checker = $this->createChecker(array(array('kid' => 'k1', 'alg' => 'RS256', 'public_key' => $publicKey)));

        $this->assertThrows('WebToPay_Exception_Callback', function () use ($checker, $callback) {
            $checker->checkSign($callback);
        });
    }

    public function testRsaKeyUnderAnEcAlgorithmIsRefused() {
        list($privateKey, $publicKey) = self::createRsaKeyPair(3072);
        $callback = self::createSignedCallback($privateKey, 'k1');
        $checker = $this->createChecker(array(array('kid' => 'k1', 'alg' => 'ES256', 'public_key' => $publicKey)));

        $this->assertThrows('WebToPay_Exception_Callback', function () use ($checker, $callback) {
            $checker->checkSign($callback);
        });
    }

    public function testUnknownAlgorithmIsRefused() {
        list($privateKey, $publicKey) = self::createRsaKeyPair(3072);
        $callback = self::createSignedCallback($privateKey, 'k1');
        $checker = $this->createChecker(array(array('kid' => 'k1', 'alg' => 'HS256', 'public_key' => $publicKey)));

        $this->assertThrows('WebToPay_Exception_Callback', function () use ($checker, $callback) {
            $checker->checkSign($callback);
        });
    }

    public function testEmptyKeyListGivesNoChecker() {
        $this->assertNull(WebToPay_Sign_SS4SignChecker::createFromKeyList('{"keys":[]}', new WebToPay_Util()));
    }

    public function testUnreadableKeyListIsRefused() {
        foreach (array('<html>Not found</html>', '{}', '{"keys":"x"}', '', null) as $keyList) {
            $this->assertThrows('WebToPayException', function () use ($keyList) {
                WebToPay_Sign_SS4SignChecker::createFromKeyList($keyList, new WebToPay_Util());
            });
        }
    }

    public function testInvalidKeyEntriesAreRefused() {
        list(, $publicKey) = self::createRsaKeyPair(3072);
        $invalidLists = array(
            array(array('kid' => 'k1', 'alg' => 'RS256', 'public_key' => $publicKey), array('kid' => 'k1', 'alg' => 'RS256', 'public_key' => $publicKey)),
            array(array('kid' => 'bad kid', 'alg' => 'RS256', 'public_key' => $publicKey)),
            array(array('kid' => 'k1', 'alg' => 'RS256')),
            array(array('kid' => 1, 'alg' => 'RS256', 'public_key' => $publicKey)),
            array('k1'),
        );
        foreach ($invalidLists as $keys) {
            $keyList = self::createKeyList($keys);
            $this->assertThrows('WebToPayException', function () use ($keyList) {
                WebToPay_Sign_SS4SignChecker::createFromKeyList($keyList, new WebToPay_Util());
            });
        }
    }

    /**
     * @param array $keys
     *
     * @return WebToPay_Sign_SS4SignChecker
     */
    private function createChecker(array $keys) {
        return WebToPay_Sign_SS4SignChecker::createFromKeyList(self::createKeyList($keys), new WebToPay_Util());
    }

    /**
     * @param string $exceptionClass
     * @param Closure $action
     */
    private function assertThrows($exceptionClass, Closure $action) {
        try {
            $action();
        } catch (Exception $exception) {
            $this->assertInstanceOf($exceptionClass, $exception);
            return;
        }
        $this->fail('Expected ' . $exceptionClass);
    }
}
