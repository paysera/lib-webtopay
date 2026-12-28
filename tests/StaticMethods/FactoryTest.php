<?php

declare(strict_types=1);

if (!class_exists(AbstractTestCase::class)) {
    include(dirname(__FILE__) . '/AbstractTestCase.php');
}

class StaticMethods_FactoryCase extends AbstractTestCase
{
    private const KEY_LIST_URL = 'https://www.paysera.com/download/callback-signing-keys.json';

    private const SIGNED_CALLBACK = ['data' => 'eA==', 'ss4' => 'eA==', 'ss4_kid' => 'k1'];

    private const SANDBOX_KEY_LIST_URL = 'https://sandbox.paysera.com/download/callback-signing-keys.json';

    public function testEachValidatorLoadsTheCurrentKeyListForItsEnvironment(): void
    {
        $this->mockOpenSslAvailability(true);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]);
        $publicKey = openssl_pkey_get_details($key)['key'];
        $client = $this->createMock(WebToPay_WebClient::class);
        $urls = [];
        $client->method('getKeyMaterial')->willReturnCallback(
            static function (string $url) use (&$urls, $publicKey): string {
                $urls[] = $url;

                return json_encode([
                    'keys' => [['kid' => (string) count($urls), 'alg' => 'RS256', 'public_key' => $publicKey]],
                ]);
            }
        );
        $factory = $this->createFactoryWithClient($client);
        $util = new WebToPay_Util();
        $data = $util->encodeSafeUrlBase64('projectid=123&orderid=42&status=1');
        openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA256);
        $callback = ['data' => $data, 'ss4' => $util->encodeSafeUrlBase64($signature)];
        $callback += ['ss1' => null, 'ss2' => null, 'ss3' => null];
        foreach ([false, false, true, false] as $index => $sandbox) {
            $validator = $factory->useSandbox($sandbox)->getCallbackValidator();
            $fields = $validator->validateAndParseData($callback + ['ss4_kid' => (string) ($index + 1)]);
            $this->assertSame('42', $fields['orderid']);
            $this->assertSame('1', $fields['status']);
        }
        $this->assertSame(
            [self::KEY_LIST_URL, self::KEY_LIST_URL, self::SANDBOX_KEY_LIST_URL, self::KEY_LIST_URL],
            $urls
        );
    }

    /**
     * @dataProvider getCallbackValidatorFailureDataProvider
     *
     * @param array<string, string> $responsesByUrl
     */
    public function testGetCallbackValidatorFailure(
        bool $openSslAvailable,
        array $responsesByUrl,
        string $expectedException,
        string $expectedMessage
    ) {
        $this->mockOpenSslAvailability($openSslAvailable);
        $client = $this->createMock(WebToPay_WebClient::class);
        $client->method('getKeyMaterial')->willReturnCallback(static function (string $url) use ($responsesByUrl) {
            return $responsesByUrl[$url];
        });
        $factory = $this->createFactoryWithClient($client, false);

        $this->expectException($expectedException);
        if ($openSslAvailable) {
            $this->expectExceptionCode(WebToPayException::E_SERVICE);
        }
        $this->expectExceptionMessage($expectedMessage);
        $factory->getCallbackValidator();
    }

    /**
     * @dataProvider getCallbackValidatorFailureDataProvider
     *
     * @param array<string, string> $responsesByUrl
     */
    public function testSignedCallbackFailure(
        bool $openSslAvailable,
        array $responsesByUrl,
        string $expectedException,
        string $expectedMessage
    ): void {
        $this->mockOpenSslAvailability($openSslAvailable);
        $client = $this->createMock(WebToPay_WebClient::class);
        $client->method('getKeyMaterial')->willReturnCallback(static function (string $url) use ($responsesByUrl) {
            return $responsesByUrl[$url];
        });

        $this->expectException($expectedException);
        $this->expectExceptionMessage($expectedMessage);
        $this->createFactoryWithClient($client)->getCallbackValidator()->validateAndParseData(self::SIGNED_CALLBACK);
    }

    public function getCallbackValidatorFailureDataProvider(): array
    {
        return [
            'Without OpenSSL no callback can be checked' => [
                'openSslAvailable' => false,
                'responsesByUrl' => [],
                'expectedException' => WebToPay_Exception_Configuration::class,
                'expectedMessage' => 'The OpenSSL extension is required to check callback signatures',
            ],
            'A key list that is not JSON stops the check' => [
                'openSslAvailable' => true,
                'responsesByUrl' => [self::KEY_LIST_URL => '<html>404 Not Found</html>'],
                'expectedException' => WebToPayException::class,
                'expectedMessage' => 'Cannot read the callback signing key list',
            ],
            'A key list without the keys field stops the check' => [
                'openSslAvailable' => true,
                'responsesByUrl' => [self::KEY_LIST_URL => '{"keys":null}'],
                'expectedException' => WebToPayException::class,
                'expectedMessage' => 'Cannot read the callback signing key list',
            ],
            'An unavailable key list stops the check' => [
                'openSslAvailable' => true,
                'responsesByUrl' => [self::KEY_LIST_URL => '{"error":"callback_signing_unavailable"}'],
                'expectedException' => WebToPayException::class,
                'expectedMessage' => 'Cannot read the callback signing key list',
            ],
            'An empty key list never enables legacy signatures' => [
                'openSslAvailable' => true,
                'responsesByUrl' => [self::KEY_LIST_URL => '{"keys":[]}'],
                'expectedException' => WebToPayException::class,
                'expectedMessage' => 'No usable key in the callback signing key list',
            ],
        ];
    }

    public function testGetCallbackValidatorStopsWhenAKeyDownloadIsRefused(): void
    {
        $this->mockOpenSslAvailability(true);
        $refusal = new WebToPayException('Key service unavailable', WebToPayException::E_SERVICE);
        $client = $this->createMock(WebToPay_WebClient::class);
        $client->expects($this->once())->method('getKeyMaterial')->with(self::KEY_LIST_URL)->willThrowException($refusal);
        $this->expectExceptionObject($refusal);
        $this->createFactoryWithClient($client, false)->getCallbackValidator();
    }

    public function testSignedCallbackIsRefusedWhenAKeyDownloadIsRefused(): void
    {
        $this->mockOpenSslAvailability(true);
        $refusal = new WebToPayException('Key service unavailable', WebToPayException::E_SERVICE);
        $client = $this->createMock(WebToPay_WebClient::class);
        $client->expects($this->once())->method('getKeyMaterial')->with(self::KEY_LIST_URL)->willThrowException($refusal);
        $this->expectExceptionObject($refusal);
        $this->createFactoryWithClient($client)->getCallbackValidator()->validateAndParseData(self::SIGNED_CALLBACK);
    }

    private function mockOpenSslAvailability(bool $available): void
    {
        $functionsMock = Mockery::mock('alias:' . WebToPay_Functions::class);
        $functionsMock->shouldReceive('function_exists')
            ->with('openssl_pkey_get_public')
            ->andReturn($available);
    }

    private function createFactoryWithClient(WebToPay_WebClient $webClientMock, bool $signedOnly = true): WebToPay_Factory
    {
        $factoryMock = $this->getMockBuilder(WebToPay_Factory::class)
            ->setConstructorArgs([['projectId' => 123, 'password' => 'abc', 'signedOnly' => $signedOnly]])
            ->onlyMethods(['getWebClient'])
            ->getMock();
        $factoryMock
            ->method('getWebClient')
            ->willReturn($webClientMock);

        return $factoryMock;
    }
}
