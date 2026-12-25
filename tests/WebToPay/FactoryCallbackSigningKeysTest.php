<?php

use PHPUnit\Framework\TestCase;

class WebToPay_FactoryCallbackSigningKeysTest_WebClient extends WebToPay_WebClient {

    /**
     * @var array
     */
    public $answers = array();

    /**
     * @var array
     */
    public $requestedUris = array();

    public function getKeyMaterial($uri) {
        $this->requestedUris[] = $uri;
        if (!isset($this->answers[$uri])) {
            throw new WebToPayException('Unexpected request ' . $uri);
        }

        return $this->answers[$uri];
    }
}

class WebToPay_FactoryCallbackSigningKeysTest_Factory extends WebToPay_Factory {

    /**
     * @var WebToPay_WebClient
     */
    public $client;

    /**
     * @var string
     */
    public $missingKeyListFile;

    protected function getWebClient() {
        return $this->client;
    }

    protected function getCallbackSigningKeysFile() {
        return $this->isCallbackSigningKeysFileConfigured() ? parent::getCallbackSigningKeysFile() : $this->missingKeyListFile;
    }
}

class WebToPay_FactoryCallbackSigningKeysTest_CaFactory extends WebToPay_Factory {

    /**
     * @return WebToPay_WebClient
     */
    public function exposeWebClient() {
        return $this->getWebClient();
    }

    /**
     * @return string
     */
    public function exposeCallbackSigningKeysFile() {
        return $this->getCallbackSigningKeysFile();
    }
}

class WebToPay_FactoryCallbackSigningKeysTest extends TestCase {

    const KEY_LIST_URL = 'https://www.paysera.com/download/callback-signing-keys.json';
    const PUBLIC_KEY_URL = 'https://www.paysera.com/download/public.key';

    /**
     * @var array
     */
    private static $rsaKeyPairs = array();

    /**
     * @var array
     */
    private $temporaryFiles = array();

    /**
     * @after
     */
    public function removeTemporaryFiles() {
        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }
        $this->temporaryFiles = array();
    }

    public function testCallbackWithSs4IsAcceptedWhenTheListHoldsAKey() {
        list($privateKey, $publicKey) = $this->createRsaKeyPair(3072);
        $factory = $this->createFactory(array(self::KEY_LIST_URL => $this->createKeyList('k1', $publicKey)));

        $callback = $this->createSs4Callback($privateKey, 'k1');
        $callback += array('ss1' => null, 'ss2' => null, 'ss3' => null);
        $data = $factory->getCallbackValidator()->validateAndParseData($callback);

        $this->assertSame('123', $data['projectid']);
        $this->assertSame(array(self::KEY_LIST_URL), $factory->client->requestedUris);
    }

    public function testLegacySignaturesAreNotCheckedWhenTheListHoldsAKey() {
        list($privateKey, $publicKey) = $this->createRsaKeyPair(3072);
        $factory = $this->createFactory(array(self::KEY_LIST_URL => $this->createKeyList('k1', $publicKey)));
        $callback = $this->createSs2Callback($privateKey);
        $validator = $factory->getCallbackValidator();

        $this->assertThrows('WebToPay_Exception_Callback', function () use ($validator, $callback) {
            $validator->validateAndParseData($callback);
        });
    }

    public function testTamperedDataIsRefused() {
        list($privateKey, $publicKey) = $this->createRsaKeyPair(3072);
        $factory = $this->createFactory(array(self::KEY_LIST_URL => $this->createKeyList('k1', $publicKey)));
        $callback = $this->createSs4Callback($privateKey, 'k1');
        $util = new WebToPay_Util();
        $callback['data'] = $util->encodeSafeUrlBase64('projectid=123&orderid=1&status=1&amount=1');
        $validator = $factory->getCallbackValidator();

        $this->assertThrows('WebToPay_Exception_Callback', function () use ($validator, $callback) {
            $validator->validateAndParseData($callback);
        });
    }

    public function testEmptyListStopsWithoutDownloadingTheLegacyKey() {
        $factory = $this->createFactory(array(self::KEY_LIST_URL => '{"keys":[]}'));
        try {
            $factory->getCallbackValidator();
            $this->fail('Expected an empty key list to be refused');
        } catch (WebToPayException $exception) {
            $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
        }
        $this->assertSame(array(self::KEY_LIST_URL), $factory->client->requestedUris);
    }

    public function testEachValidatorLoadsTheCurrentKeyListForItsEnvironment() {
        list($privateKey, $publicKey) = $this->createRsaKeyPair(3072);
        $sandbox = 'https://sandbox.paysera.com/download/callback-signing-keys.json';
        $factory = $this->createFactory(array(
            self::KEY_LIST_URL => $this->createKeyList('k1', $publicKey),
            $sandbox => $this->createKeyList('sandbox', $publicKey),
        ));
        $factory->getCallbackValidator()->validateAndParseData($this->createSs4Callback($privateKey, 'k1'));
        $factory->client->answers[self::KEY_LIST_URL] = $this->createKeyList('k2', $publicKey);
        $factory->getCallbackValidator()->validateAndParseData($this->createSs4Callback($privateKey, 'k2'));
        $factory->useSandbox(true)->getCallbackValidator()->validateAndParseData(
            $this->createSs4Callback($privateKey, 'sandbox')
        );
        $this->assertSame(array(self::KEY_LIST_URL, self::KEY_LIST_URL, $sandbox), $factory->client->requestedUris);
        $this->assertNotSame($factory->getUrlBuilder(), $factory->useSandbox(false)->getUrlBuilder());
    }

    public function testUnreadableListIsRefusedWithoutFallingBackToThePublicKey() {
        list(, $publicKey) = $this->createRsaKeyPair(2048);
        $factory = $this->createFactory(array(
            self::KEY_LIST_URL => '<html>Not found</html>',
            self::PUBLIC_KEY_URL => $publicKey,
        ));

        $this->assertThrows('WebToPayException', function () use ($factory) {
            $factory->getCallbackValidator();
        });
        $this->assertSame(array(self::KEY_LIST_URL), $factory->client->requestedUris);
    }

    public function testKeyListWithKeysAsAnObjectIsRefusedWithoutFallingBackToThePublicKey() {
        list(, $publicKey) = $this->createRsaKeyPair(2048);
        $factory = $this->createFactory(array(
            self::KEY_LIST_URL => '{"keys":{}}',
            self::PUBLIC_KEY_URL => $publicKey,
        ));

        $this->assertThrows('WebToPayException', function () use ($factory) {
            $factory->getCallbackValidator();
        });
        $this->assertSame(array(self::KEY_LIST_URL), $factory->client->requestedUris);
    }

    public function testEncryptedCallbackIsRefusedWithAnEmptyPasswordWhileAKeyIsPublished() {
        list(, $publicKey) = $this->createRsaKeyPair(3072);
        $factory = $this->createFactory(
            array(self::KEY_LIST_URL => $this->createKeyList('k1', $publicKey)),
            array('password' => '')
        );
        $callback = array('data' => $this->createEncryptedCallbackData(''));
        $validator = $factory->getCallbackValidator();

        $this->assertThrows('WebToPay_Exception_Configuration', function () use ($validator, $callback) {
            $validator->validateAndParseData($callback);
        });
    }

    public function testPartialSandboxRoutesKeepTheOtherDefaults() {
        $factory = $this->createFactory(array(), array(
            'routes' => array('sandbox' => array('payment' => 'https://example.com/pay/')),
        ));
        $this->assertSame(self::PUBLIC_KEY_URL, $factory->getUrlBuilder()->buildForPublicKey());
        $sandbox = $factory->useSandbox(true)->getUrlBuilder();
        $this->assertSame('https://sandbox.paysera.com/download/public.key', $sandbox->buildForPublicKey());
        $this->assertSame('https://example.com/pay/', $sandbox->getPaymentUrl());
    }

    public function testSwitchingEnvironmentsSelectsTheMatchingFile() {
        list($privateKey, $publicKey) = $this->createRsaKeyPair(3072);
        $factory = $this->createFactory(array(), array(
            'callbackSigningKeysFile' => $this->createTemporaryFile($this->createKeyList('live', $publicKey)),
            'sandboxCallbackSigningKeysFile' => $this->createTemporaryFile($this->createKeyList('sandbox', $publicKey)),
        ));
        foreach (array('live', 'sandbox', 'live') as $id) {
            $validator = $factory->useSandbox($id === 'sandbox')->getCallbackValidator();
            $result = $validator->validateAndParseData($this->createSs4Callback($privateKey, $id));
            $this->assertSame('123', $result['projectid']);
        }
        $this->assertSame(array(), $factory->client->requestedUris);
    }

    public function testSandboxCannotReuseTheProductionFile() {
        list(, $publicKey) = $this->createRsaKeyPair(3072);
        $file = $this->createTemporaryFile($this->createKeyList('live', $publicKey));
        foreach (array('', $file) as $sandboxFile) {
            $factory = $this->createFactory(array(), array(
                'callbackSigningKeysFile' => $file,
                'sandboxCallbackSigningKeysFile' => $sandboxFile,
            ));
            $this->assertThrows('WebToPay_Exception_Configuration', function () use ($factory) {
                $factory->useSandbox(true)->getCallbackValidator();
            });
            $this->assertSame(array(), $factory->client->requestedUris);
        }
    }

    public function testSavedKeyListMustBeALocalPath() {
        $files = array(
            'https://example.com/keys.json',
            'php://filter/resource=/etc/passwd',
            'phar://x.phar/keys.json',
            'data:application/json,{"keys":[]}',
            'DATA:text/plain;base64,e30=',
        );
        foreach ($files as $file) {
            $factory = $this->createFactory(array(), array('callbackSigningKeysFile' => $file));

            $this->assertThrows('WebToPay_Exception_Configuration', function () use ($factory) {
                $factory->getCallbackValidator();
            });
            $this->assertSame(array(), $factory->client->requestedUris);
        }
    }

    public function testCaFileOptionIsTriedFirst() {
        $factory = new WebToPay_FactoryCallbackSigningKeysTest_CaFactory(
            array('projectId' => '123', 'caFile' => '/srv/ca/paysera.pem')
        );

        $candidates = $factory->exposeWebClient()->getCaFileCandidates(true);

        $this->assertSame('/srv/ca/paysera.pem', $candidates[0]);
    }

    public function testEmptyCaFileOptionMeansNoCaFile() {
        $factory = new WebToPay_FactoryCallbackSigningKeysTest_CaFactory(array('projectId' => '123', 'caFile' => ''));

        $candidates = $factory->exposeWebClient()->getCaFileCandidates(true);

        $this->assertSame(null, $candidates[0]);
        $this->assertFalse(in_array('', $candidates, true));
    }

    public function testSavedKeyListIsUsedInsteadOfFetching() {
        list($privateKey, $publicKey) = $this->createRsaKeyPair(3072);
        $file = $this->createTemporaryFile($this->createKeyList('k1', $publicKey));
        $factory = $this->createFactory(array(), array('callbackSigningKeysFile' => $file));

        $data = $factory->getCallbackValidator()->validateAndParseData($this->createSs4Callback($privateKey, 'k1'));

        $this->assertSame('123', $data['projectid']);
        $this->assertSame(array(), $factory->client->requestedUris);
    }

    public function testSavedKeyListWithoutAKeyIsRefused() {
        $file = $this->createTemporaryFile('{"keys":[]}');
        $factory = $this->createFactory(array(), array('callbackSigningKeysFile' => $file));

        $this->assertThrows('WebToPay_Exception_Configuration', function () use ($factory) {
            $factory->getCallbackValidator();
        });
        $this->assertSame(array(), $factory->client->requestedUris);
    }

    public function testConfiguredSavedKeyListThatIsMissingIsRefused() {
        $factory = $this->createFactory(array(), array('callbackSigningKeysFile' => sys_get_temp_dir() . '/missing-' . uniqid() . '.json'));

        $this->assertThrows('WebToPay_Exception_Configuration', function () use ($factory) {
            $factory->getCallbackValidator();
        });
        $this->assertSame(array(), $factory->client->requestedUris);
    }

    public function testEmptySavedKeyListOptionIsTreatedAsUnset() {
        list($privateKey, $publicKey) = $this->createRsaKeyPair(3072);
        $factory = $this->createFactory(
            array(self::KEY_LIST_URL => $this->createKeyList('k1', $publicKey)),
            array('callbackSigningKeysFile' => '')
        );

        $data = $factory->getCallbackValidator()->validateAndParseData($this->createSs4Callback($privateKey, 'k1'));

        $this->assertSame('123', $data['projectid']);
        $this->assertSame(array(self::KEY_LIST_URL), $factory->client->requestedUris);
    }

    public function testCustomRoutesWithoutTheKeyListRouteUseTheDefaultKeyList() {
        list($privateKey, $publicKey) = $this->createRsaKeyPair(3072);
        $factory = $this->createFactory(
            array(self::KEY_LIST_URL => $this->createKeyList('k1', $publicKey)),
            array('routes' => array(WebToPay_Factory::ENV_PRODUCTION => array(
                'publicKey' => 'https://example.com/public.key',
                'payment' => 'https://bank.paysera.com/pay/',
                'paymentMethodList' => 'https://www.paysera.com/new/api/paymentMethods/',
                'smsAnswer' => 'https://bank.paysera.com/psms/respond/',
            )))
        );

        $factory->getCallbackValidator()->validateAndParseData($this->createSs4Callback($privateKey, 'k1'));

        $this->assertSame(array(self::KEY_LIST_URL), $factory->client->requestedUris);
    }

    public function testSandboxUsesTheSandboxKeyList() {
        $sandboxKeyList = 'https://sandbox.paysera.com/download/callback-signing-keys.json';
        list(, $publicKey) = $this->createRsaKeyPair(3072);
        $factory = $this->createFactory(array($sandboxKeyList => $this->createKeyList('k1', $publicKey)));
        $factory->useSandbox(true);

        $factory->getCallbackValidator();

        $this->assertSame(array($sandboxKeyList), $factory->client->requestedUris);
    }

    public function testExistingDefaultSavedKeyListIsUsedInsteadOfFetching() {
        list($privateKey, $publicKey) = $this->createRsaKeyPair(3072);
        $factory = $this->createFactory(array());
        $factory->missingKeyListFile = $this->createTemporaryFile($this->createKeyList('k1', $publicKey));

        $factory->getCallbackValidator()->validateAndParseData($this->createSs4Callback($privateKey, 'k1'));

        $this->assertSame(array(), $factory->client->requestedUris);
    }

    public function testDefaultSavedKeyListSitsNextToTheLibrary() {
        $factory = new WebToPay_FactoryCallbackSigningKeysTest_CaFactory(array('projectId' => '123'));
        $this->assertSame(WebToPay::LIBRARY_DIR . '/callback-signing-keys.json', $factory->exposeCallbackSigningKeysFile());

        $factory->useSandbox(true);
        $this->assertSame(
            WebToPay::LIBRARY_DIR . '/callback-signing-keys-sandbox.json',
            $factory->exposeCallbackSigningKeysFile()
        );
    }

    public function testRequestsCarryTheVersionThatMakesPayseraAddSs4() {
        $factory = new WebToPay_Factory(array('projectId' => '123', 'password' => 'secret'));
        $request = $factory->getRequestBuilder()->buildRequest(array(
            'orderid' => '1',
            'accepturl' => 'https://example.com/accept',
            'cancelurl' => 'https://example.com/cancel',
            'callbackurl' => 'https://example.com/callback',
        ));
        $util = new WebToPay_Util();
        $fields = $util->parseHttpQuery($util->decodeSafeUrlBase64($request['data']));

        $this->assertSame('4.0.0', $fields['version']);
        $this->assertGreaterThanOrEqual(4.0, floatval($fields['version']));
    }

    /**
     * @param array $answers
     * @param array $configuration
     *
     * @return WebToPay_FactoryCallbackSigningKeysTest_Factory
     */
    private function createFactory(array $answers, array $configuration = array()) {
        $factory = new WebToPay_FactoryCallbackSigningKeysTest_Factory(
            array_merge(array('projectId' => '123', 'password' => 'secret'), $configuration)
        );
        $factory->client = new WebToPay_FactoryCallbackSigningKeysTest_WebClient();
        $factory->client->answers = $answers;
        $factory->missingKeyListFile = sys_get_temp_dir() . '/missing-' . uniqid() . '.json';

        return $factory;
    }

    /**
     * @param integer $bits
     *
     * @return array
     */
    private function createRsaKeyPair($bits) {
        if (!isset(self::$rsaKeyPairs[$bits])) {
            $key = openssl_pkey_new(array('private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
            openssl_pkey_export($key, $privateKey);
            $details = openssl_pkey_get_details($key);
            self::$rsaKeyPairs[$bits] = array($privateKey, $details['key']);
        }

        return self::$rsaKeyPairs[$bits];
    }

    /**
     * @param string $keyId
     * @param string $publicKey
     *
     * @return string
     */
    private function createKeyList($keyId, $publicKey) {
        return json_encode(array('keys' => array(array('kid' => $keyId, 'alg' => 'RS256', 'public_key' => $publicKey))));
    }

    /**
     * @param string $privateKey
     * @param string $keyId
     *
     * @return array
     */
    private function createSs4Callback($privateKey, $keyId) {
        $util = new WebToPay_Util();
        $data = $util->encodeSafeUrlBase64('projectid=123&orderid=1&status=1&amount=100');
        openssl_sign($data, $signature, $privateKey, OPENSSL_ALGO_SHA256);

        return array('data' => $data, 'ss4' => $util->encodeSafeUrlBase64($signature), 'ss4_kid' => $keyId);
    }

    /**
     * @param string $password
     *
     * @return string
     */
    private function createEncryptedCallbackData($password) {
        $util = new WebToPay_Util();
        $query = 'projectid=123&orderid=1&status=1&amount=100';
        if (PHP_VERSION_ID < 70100) {
            return $util->encodeSafeUrlBase64(str_repeat("\0", 12) . $query . str_repeat("\0", 16));
        }
        $iv = openssl_random_pseudo_bytes(12);
        $ciphertext = openssl_encrypt($query, 'aes-256-gcm', $password, OPENSSL_RAW_DATA, $iv, $tag);

        return $util->encodeSafeUrlBase64($iv . $ciphertext . $tag);
    }

    /**
     * @param string $privateKey
     *
     * @return array
     */
    private function createSs2Callback($privateKey) {
        $util = new WebToPay_Util();
        $data = $util->encodeSafeUrlBase64('projectid=123&orderid=1&status=1&amount=100');
        openssl_sign($data, $signature, $privateKey);

        return array('data' => $data, 'ss1' => md5($data . 'secret'), 'ss2' => $util->encodeSafeUrlBase64($signature));
    }

    /**
     * @param string $content
     *
     * @return string
     */
    private function createTemporaryFile($content) {
        $file = tempnam(sys_get_temp_dir(), 'wtp');
        file_put_contents($file, $content);
        $this->temporaryFiles[] = $file;

        return $file;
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
