<?php

use PHPUnit\Framework\TestCase;

class WebToPay_Sign_SS4SignCheckerTest_CurveChecker extends WebToPay_Sign_SS4SignChecker {

    /**
     * @param string $publicKey
     * @param string $curve
     *
     * @return boolean
     */
    public function isOnCurveFromKey($publicKey, $curve) {
        return $this->isOnCurve(array('key' => $publicKey), $curve);
    }
}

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

    public function testValidRs384SignatureIsAccepted() {
        list($privateKey, $publicKey) = self::createRsaKeyPair(3072);

        $this->assertTrue(
            $this->createChecker(array(array('kid' => 'k1', 'alg' => 'RS384', 'public_key' => $publicKey)))
                ->checkSign(self::createSignedCallback($privateKey, 'k1', OPENSSL_ALGO_SHA384))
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

    public function testEcSignaturesAreAcceptedOnEveryPhpVersion() {
        $fixtures = self::loadEcFixtures();
        foreach ($fixtures['signatures'] as $fixture) {
            $checker = $this->createChecker(array(
                array('kid' => 'e1', 'alg' => $fixture['alg'], 'public_key' => $fixture['public_key']),
            ));

            $this->assertTrue(
                $checker->checkSign(array('data' => $fixtures['data'], 'ss4' => $fixture['ss4'], 'ss4_kid' => 'e1')),
                $fixture['name']
            );
        }
    }

    public function testEcKeyUnderTheOtherCurveIsRefused() {
        $fixtures = self::loadEcFixtures();
        $otherAlgorithm = array('ES256' => 'ES384', 'ES384' => 'ES256');
        foreach ($fixtures['signatures'] as $fixture) {
            $this->assertInvalidKeyList(self::createKeyList(array(
                array('kid' => 'e1', 'alg' => $otherAlgorithm[$fixture['alg']], 'public_key' => $fixture['public_key']),
            )));
        }
    }

    public function testCurveIsReadFromTheKeyWherePhpDoesNotReportIt() {
        $fixtures = self::loadEcFixtures();
        $curves = array('ES256' => 'prime256v1', 'ES384' => 'secp384r1');
        $checker = new WebToPay_Sign_SS4SignCheckerTest_CurveChecker(array(), new WebToPay_Util());
        list(, $rsaPublicKey) = self::createRsaKeyPair(3072);

        foreach ($fixtures['signatures'] as $fixture) {
            foreach ($curves as $algorithm => $curve) {
                $this->assertSame(
                    $algorithm === $fixture['alg'],
                    $checker->isOnCurveFromKey($fixture['public_key'], $curve),
                    $fixture['name'] . ' on ' . $curve
                );
            }
        }
        $this->assertFalse($checker->isOnCurveFromKey($rsaPublicKey, 'prime256v1'));
        $this->assertFalse($checker->isOnCurveFromKey('-----BEGIN PUBLIC KEY-----MIIB-----END PUBLIC KEY-----', 'prime256v1'));
        $this->assertFalse($checker->isOnCurveFromKey('', 'secp384r1'));
    }

    public function testUnknownKeyIdIsNamedOnlyWhenWellFormed() {
        list($privateKey, $publicKey) = self::createRsaKeyPair(3072);
        $checker = $this->createChecker(array(array('kid' => 'k1', 'alg' => 'RS256', 'public_key' => $publicKey)));
        $cases = array(
            'k2' => 'Unknown callback signing key id: k2',
            "k2\nforged log line" => 'Malformed callback signing key id',
            str_repeat('k', 65) => 'Malformed callback signing key id',
        );
        foreach ($cases as $keyId => $expectedMessage) {
            try {
                $checker->checkSign(self::createSignedCallback($privateKey, $keyId));
                $this->fail('Expected a refusal of key id ' . $keyId);
            } catch (WebToPay_Exception_Callback $exception) {
                $this->assertSame($expectedMessage, $exception->getMessage());
                $this->assertSame($keyId === 'k2' ? WebToPayException::E_UNKNOWN_KEY_ID : 0, $exception->getCode());
            }
        }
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

    /**
     * @dataProvider refusedCallbackProvider
     *
     * @param string $expectedMessage
     * @param array $removedFields
     * @param array $addedFields
     */
    public function testRefusedCallbackThrows($expectedMessage, array $removedFields, array $addedFields, $expectedCode = 0) {
        list($privateKey, $publicKey) = self::createRsaKeyPair(3072);
        $callback = array_merge(
            array_diff_key(self::createSignedCallback($privateKey, 'k1'), array_flip($removedFields)),
            $addedFields
        );
        $checker = $this->createChecker(array(array('kid' => 'k1', 'alg' => 'RS256', 'public_key' => $publicKey)));

        try {
            $checker->checkSign($callback);
            $this->fail('Expected a callback error');
        } catch (WebToPay_Exception_Callback $exception) {
            $this->assertSame($expectedMessage, $exception->getMessage());
            $this->assertSame($expectedCode, $exception->getCode());
        }
    }

    /**
     * @return array
     */
    public static function refusedCallbackProvider() {
        $missingSignature = 'Missing callback field: ss4. Read Callback signatures in the README '
            . 'before changing Used documentation version to 4.0.';
        $missing = WebToPayException::E_MISSING_SIGNATURE;
        return array(
            'only a legacy signature' => array(
                $missingSignature,
                array('ss4'),
                array('ss2' => 'legacy'),
                $missing,
            ),
            'no key id' => array('Missing callback field: ss4_kid', array('ss4_kid'), array(), $missing),
            'empty key id' => array('Missing callback field: ss4_kid', array(), array('ss4_kid' => ''), $missing),
            'no data' => array('Missing callback field: data', array('data'), array()),
            'empty data' => array('Invalid callback field: data', array(), array('data' => '')),
            'array signature' => array('Invalid callback field: ss4', array(), array('ss4' => array())),
            'empty signature' => array($missingSignature, array(), array('ss4' => ''), $missing),
        );
    }

    public function testSignatureWithCharactersOutsideBase64IsRefused() {
        list($privateKey, $publicKey) = self::createRsaKeyPair(3072);
        $callback = self::createSignedCallback($privateKey, 'k1');
        $callback['ss4'] = substr($callback['ss4'], 0, 10) . '!' . substr($callback['ss4'], 10);

        $this->assertFalse(
            $this->createChecker(array(array('kid' => 'k1', 'alg' => 'RS256', 'public_key' => $publicKey)))
                ->checkSign($callback)
        );
    }

    public function testUnreadableKeyListIsRefused() {
        foreach (array('<html>Not found</html>', '{}', '[]', '{"keys":"x"}', '{"keys":{}}', '{"keys":[]}', '', null) as $keyList) {
            $this->assertInvalidKeyList($keyList);
        }
        list(, $publicKey) = self::createRsaKeyPair(3072);
        $entry = array('kid' => 'k1', 'alg' => 'RS256', 'public_key' => $publicKey);
        $this->assertInvalidKeyList(json_encode(array('keys' => (object) array($entry))));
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
            $this->assertInvalidKeyList(self::createKeyList($keys));
        }
    }

    public function testInvalidEntriesDoNotDisableOtherKeys() {
        list($privateKey, $publicKey) = self::createRsaKeyPair(3072);
        list(, $shortKey) = self::createRsaKeyPair(2048);
        $valid = array('kid' => 'current', 'alg' => 'RS256', 'public_key' => $publicKey);
        $other = array('kid' => 'other') + $valid;
        $invalidEntries = array(
            array($other, $other, $other),
            array(array('kid' => 'other'), $other),
            array($other, array('kid' => 'other')),
            array(array('kid' => 'other', 'alg' => 'RS256')),
            array(array('alg' => array()) + $other),
            array(array('public_key' => 42) + $other),
            array(array('public_key' => 'file:///etc/ssl/certs/ca-certificates.crt') + $other),
            array(array('public_key' => '-----BEGIN PUBLIC KEY-----broken') + $other),
            array(array('public_key' => $shortKey) + $other),
            array(array('alg' => 'HS256') + $other),
            array(array('alg' => 'ES256') + $other),
        );
        $currentCallback = self::createSignedCallback($privateKey, 'current');
        $otherCallback = self::createSignedCallback($privateKey, 'other');

        foreach ($invalidEntries as $entries) {
            $this->assertInvalidKeyList(self::createKeyList($entries));
            $entries[] = array('kid' => 'bad:id') + $valid;
            $entries[] = null;
            $entries[] = $valid;
            $checker = $this->createChecker($entries);

            $this->assertTrue($checker->checkSign($currentCallback));
            try {
                $checker->checkSign($otherCallback);
                $this->fail('Expected a key list error');
            } catch (WebToPayException $exception) {
                $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
            }
        }
    }

    /**
     * @return array
     */
    private static function loadEcFixtures() {
        return json_decode(file_get_contents(__DIR__ . '/../../fixtures/ec-signatures.json'), true);
    }

    /**
     * @param array $keys
     *
     * @return WebToPay_Sign_SS4SignChecker
     */
    private function createChecker(array $keys) {
        return WebToPay_Sign_SS4SignChecker::createFromKeyList(self::createKeyList($keys), new WebToPay_Util());
    }

    private function assertInvalidKeyList($json) {
        try {
            WebToPay_Sign_SS4SignChecker::createFromKeyList($json, new WebToPay_Util());
            $this->fail('Expected a key list error');
        } catch (WebToPayException $exception) {
            $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
        }
    }
}
