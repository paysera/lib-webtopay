<?php

use PHPUnit\Framework\TestCase;

class WebToPay_KeyCacheTest_WebClient extends WebToPay_WebClient
{
    public $answer = '';

    public $downloads = [];

    public function getKeyMaterial($uri)
    {
        $this->downloads[] = $uri;
        if ($this->answer === null) {
            throw new WebToPayException('Key service unavailable', WebToPayException::E_SERVICE);
        }

        return $this->answer;
    }
}

class WebToPay_KeyCacheTest_Factory extends WebToPay_Factory
{
    public $client;

    protected function getWebClient()
    {
        return $this->client;
    }
}

class WebToPay_KeyCacheTest extends TestCase
{
    const KEY_URL = 'https://www.paysera.com/download/callback-signing-keys.json';

    const SANDBOX_KEY_URL = 'https://sandbox.paysera.com/download/callback-signing-keys.json';

    private static $keyPairs = [];

    private $directory;

    private $client;

    /**
     * @before
     */
    public function createDirectory()
    {
        $this->directory = sys_get_temp_dir() . '/webtopay-key-cache-' . uniqid('', true);
        mkdir($this->directory, 0700);
        $this->client = new WebToPay_KeyCacheTest_WebClient();
        $this->client->answer = $this->publish('old');
    }

    /**
     * @after
     */
    public function removeDirectory()
    {
        array_map('unlink', glob($this->directory . '/*'));
        rmdir($this->directory);
    }

    public function testCallbacksWithoutSignatureFieldsNeverDownloadAKey()
    {
        foreach ([[], ['keyCacheDirectory' => $this->directory]] as $configuration) {
            foreach ([['data' => 'x'], ['data' => 'x', 'ss4' => null]] as $callback) {
                $exception = $this->refuse($configuration + ['signedOnly' => true], $callback);
                $this->assertInstanceOf('WebToPay_Exception_Callback', $exception);
                $this->assertStringStartsWith('Only callbacks signed by Paysera are accepted', $exception->getMessage());
            }
        }
        $this->assertSame([], $this->client->downloads);
    }

    public function testUnusableSignatureFieldsNeverDownloadAKey()
    {
        foreach ([['ss1' => 'x'], ['ss4' => 'x'], ['ss4' => 'eA==', 'ss4_kid' => '/'], ['ss4' => 'e A', 'ss4_kid' => 'old']] as $fields) {
            $exception = $this->refuse(['signedOnly' => true], $fields + ['data' => 'x']);
            $this->assertInstanceOf('WebToPay_Exception_Callback', $exception);
        }
        $this->assertSame([], $this->client->downloads);
    }

    public function testNormalCallbacksShareOneDownload()
    {
        foreach ([true, false, true] as $signedOnly) {
            $this->accept(['keyCacheDirectory' => $this->directory, 'signedOnly' => $signedOnly], $this->sign('old'));
        }
        $this->assertSame([self::KEY_URL], $this->client->downloads);
    }

    public function testWithoutADirectoryEachFactoryDownloadsAndWritesNothing()
    {
        $this->accept(['signedOnly' => true], $this->sign('old'));
        $this->accept(['signedOnly' => true, 'keyCacheDirectory' => ''], $this->sign('old'));
        $this->assertCount(2, $this->client->downloads);
        $this->assertSame([], glob($this->directory . '/*'));
    }

    public function testRepeatedBadCallbacksDownloadOncePerInterval()
    {
        $configuration = ['keyCacheDirectory' => $this->directory, 'signedOnly' => true];
        for ($i = 0; $i < 20; $i++) {
            $this->refuse($configuration, $this->sign('unknown'));
        }
        $this->assertCount(1, $this->client->downloads);

        $this->age('.lock', WebToPay_KeyCache::REFRESH_INTERVAL);
        for ($i = 0; $i < 20; $i++) {
            $this->refuse($configuration, $this->sign('unknown'));
        }
        $this->assertCount(2, $this->client->downloads);
        $this->accept($configuration, $this->sign('old'));
        $this->assertCount(2, $this->client->downloads);
    }

    public function testRotatedKeyIsAcceptedAfterTheInterval()
    {
        $configuration = ['keyCacheDirectory' => $this->directory, 'signedOnly' => true];
        $this->accept($configuration, $this->sign('old'));
        $this->client->answer = $this->publish('new');
        $this->refuse($configuration, $this->sign('new'));
        $this->assertCount(1, $this->client->downloads);

        $this->age('.lock', WebToPay_KeyCache::REFRESH_INTERVAL);
        $this->accept($configuration, $this->sign('new'));
        $this->accept($configuration, $this->sign('new'));
        $this->refuse($configuration, $this->sign('old'));
        $this->assertCount(2, $this->client->downloads);
    }

    public function testExpiredKeyIsNeverUsedWhenTheDownloadFails()
    {
        $configuration = ['keyCacheDirectory' => $this->directory, 'signedOnly' => true];
        $this->accept($configuration, $this->sign('old'));
        $this->age('.cache', WebToPay_KeyCache::LIFETIME);
        $this->age('.lock', WebToPay_KeyCache::LIFETIME);
        $this->client->answer = null;
        for ($i = 0; $i < 5; $i++) {
            $exception = $this->refuse($configuration, $this->sign('old'));
            $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
        }
        $this->assertCount(2, $this->client->downloads);

        $this->client->answer = $this->publish('old');
        $this->age('.lock', WebToPay_KeyCache::REFRESH_INTERVAL);
        $this->accept($configuration, $this->sign('old'));
        $this->assertCount(3, $this->client->downloads);
    }

    public function testFailedRefreshRefusesAnUnknownKeyAndKeepsTheCurrentOne()
    {
        $configuration = ['keyCacheDirectory' => $this->directory, 'signedOnly' => true];
        $this->accept($configuration, $this->sign('old'));
        $this->age('.lock', WebToPay_KeyCache::REFRESH_INTERVAL);
        $this->client->answer = null;
        $this->refuse($configuration, $this->sign('new'));
        $this->accept($configuration, $this->sign('old'));
        $this->assertCount(2, $this->client->downloads);
    }

    public function testTimestampsInTheFutureAreNotTrusted()
    {
        $configuration = ['keyCacheDirectory' => $this->directory, 'signedOnly' => true];
        $this->accept($configuration, $this->sign('old'));
        $this->age('.cache', -3600);
        $this->age('.lock', -3600);
        $this->accept($configuration, $this->sign('old'));
        $this->assertCount(2, $this->client->downloads);
    }

    public function testUnusableDownloadIsNotSaved()
    {
        $this->client->answer = '{"keys":[]}';
        $this->refuse(['keyCacheDirectory' => $this->directory, 'signedOnly' => true], $this->sign('old'));
        $this->assertSame([], glob($this->directory . '/*.cache'));
    }

    public function testDamagedCacheFileIsReplacedAfterTheInterval()
    {
        $configuration = ['keyCacheDirectory' => $this->directory, 'signedOnly' => true];
        $this->accept($configuration, $this->sign('old'));
        $files = glob($this->directory . '/*.cache');
        file_put_contents($files[0], time() . "\n" . '{"keys":[');
        foreach ([true, false] as $signedOnly) {
            $exception = $this->refuse(['signedOnly' => $signedOnly] + $configuration, $this->sign('old'));
            $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
        }
        $this->assertCount(1, $this->client->downloads);

        $this->age('.lock', WebToPay_KeyCache::REFRESH_INTERVAL);
        $this->accept(['signedOnly' => false] + $configuration, $this->sign('old'));
        $this->assertCount(2, $this->client->downloads);
    }

    public function testAnEncryptedCallbackNeedsAUsableSavedKey()
    {
        $configuration = ['keyCacheDirectory' => $this->directory, 'signedOnly' => false];
        $this->accept($configuration, $this->sign('old'));
        $files = glob($this->directory . '/*.cache');
        file_put_contents($files[0], time() . "\n" . '{"keys":[]}');
        $exception = $this->refuse($configuration, ['data' => 'x']);
        $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
    }

    public function testTheSandboxHasItsOwnKey()
    {
        $configuration = ['keyCacheDirectory' => $this->directory, 'signedOnly' => true];
        $this->accept($configuration, $this->sign('old'));
        $factory = $this->createFactory($configuration);
        $production = $factory->getCallbackValidator();
        $factory->useSandbox(true);
        $production->validateAndParseData($this->sign('old'));
        $this->assertSame([self::KEY_URL], $this->client->downloads);

        $this->createFactory($configuration)->useSandbox(true)->getCallbackValidator()
            ->validateAndParseData($this->sign('old'));
        $this->assertSame([self::KEY_URL, self::SANDBOX_KEY_URL], $this->client->downloads);
    }

    public function testUnwritableDirectoryIsAConfigurationError()
    {
        $exception = $this->refuse(
            ['keyCacheDirectory' => $this->directory . '/missing', 'signedOnly' => true],
            $this->sign('old')
        );
        $this->assertInstanceOf('WebToPay_Exception_Configuration', $exception);
        $this->assertSame([], $this->client->downloads);
    }

    public function testBusyRefreshNeverDownloads()
    {
        $configuration = ['keyCacheDirectory' => $this->directory, 'signedOnly' => true];
        $this->accept($configuration, $this->sign('old'));
        $this->age('.lock', WebToPay_KeyCache::REFRESH_INTERVAL);
        $lock = $this->holdLock();
        $this->accept($configuration, $this->sign('old'));
        $this->refuse($configuration, $this->sign('unknown'));

        $this->age('.cache', WebToPay_KeyCache::LIFETIME);
        $exception = $this->refuse($configuration, $this->sign('old'));
        $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
        $this->assertCount(1, $this->client->downloads);
        fclose($lock);
    }

    public function testReusedValidatorWithoutADirectoryDownloadsAgainAfterTheLifetime()
    {
        $signer = new WebToPay_Sign_DownloadedKeySignChecker($this->client, self::KEY_URL, new WebToPay_Util());
        $this->assertTrue($signer->checkSign($this->sign('old')));
        $this->assertTrue($signer->checkSign($this->sign('old')));
        $this->assertCount(1, $this->client->downloads);

        foreach ([time() - WebToPay_KeyCache::LIFETIME, time() + 3600] as $index => $downloadedAt) {
            $property = new ReflectionProperty($signer, 'downloadedAt');
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue($signer, $downloadedAt);
            $this->client->answer = null;
            try {
                $signer->checkSign($this->sign('old'));
                $this->fail('An expired key was used');
            } catch (WebToPayException $exception) {
                $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
            }
            $this->client->answer = $this->publish('old');
            $this->assertTrue($signer->checkSign($this->sign('old')));
            $this->assertCount(3 + 2 * $index, $this->client->downloads);
        }
    }

    public function testSavedListIsUsedInsteadOfTheCache()
    {
        $file = $this->directory . '/saved.json';
        file_put_contents($file, $this->publish('saved'));
        $configuration = ['keyCacheDirectory' => $this->directory, 'callbackSigningKeysFile' => $file];
        $this->accept($configuration, $this->sign('saved'));
        $this->refuse($configuration, $this->sign('old'));
        $this->assertSame([], $this->client->downloads);
        $this->assertSame([$file], glob($this->directory . '/*'));
    }

    private function createFactory(array $configuration)
    {
        $factory = new WebToPay_KeyCacheTest_Factory($configuration + ['projectId' => 123, 'password' => 'secret']);
        $factory->client = $this->client;

        return $factory;
    }

    private function accept(array $configuration, array $callback)
    {
        $data = $this->createFactory($configuration)->getCallbackValidator()->validateAndParseData($callback);
        $this->assertSame('42', $data['orderid']);
    }

    private function refuse(array $configuration, array $callback)
    {
        try {
            $this->createFactory($configuration)->getCallbackValidator()->validateAndParseData($callback);
        } catch (WebToPayException $exception) {
            return $exception;
        }
        $this->fail('The callback was accepted');
    }

    private function age($suffix, $seconds)
    {
        foreach (glob($this->directory . '/*' . $suffix) as $file) {
            $parts = explode("\n", file_get_contents($file), 2);
            $parts[0] = (string) (time() - $seconds);
            file_put_contents($file, implode("\n", $parts));
        }
    }

    private function holdLock()
    {
        $files = glob($this->directory . '/*.lock');
        $lock = fopen($files[0], 'c+b');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));

        return $lock;
    }

    private function getKeyPair($name)
    {
        if (!isset(self::$keyPairs[$name])) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]);
            $details = openssl_pkey_get_details($key);
            self::$keyPairs[$name] = [$key, $details['key']];
        }

        return self::$keyPairs[$name];
    }

    private function publish($name)
    {
        list(, $publicKey) = $this->getKeyPair($name);

        return json_encode(['keys' => [['kid' => $name, 'alg' => 'RS256', 'public_key' => $publicKey]]]);
    }

    private function sign($name)
    {
        list($privateKey) = $this->getKeyPair($name);
        $util = new WebToPay_Util();
        $data = $util->encodeSafeUrlBase64('projectid=123&orderid=42&status=1');
        openssl_sign($data, $signature, $privateKey, OPENSSL_ALGO_SHA256);

        return ['data' => $data, 'ss4' => $util->encodeSafeUrlBase64($signature), 'ss4_kid' => $name];
    }
}
