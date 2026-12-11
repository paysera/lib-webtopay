<?php

declare(strict_types=1);

if (!class_exists(AbstractTestCase::class)) {
    include(dirname(__FILE__) . '/AbstractTestCase.php');
}

class StaticMethods_FactoryCase extends AbstractTestCase
{
    private const KEY_LIST_URL = 'https://www.paysera.com/download/callback-signing-keys.json';

    private const PUBLIC_KEY_URL = 'https://www.paysera.com/download/public.key';

    /**
     * @dataProvider getCallbackValidatorSignerDataProvider
     *
     * @param array<string, string> $responsesByUrl
     */
    public function testGetCallbackValidatorSigner(array $responsesByUrl, string $expectedSignerClass)
    {
        $this->mockOpenSslAvailability(true);
        $factory = $this->createFactoryWithResponses($responsesByUrl);

        $validator = $factory->getCallbackValidator();

        $reflectionProperty = (new ReflectionClass($validator))->getProperty('signer');
        $reflectionProperty->setAccessible(true);
        $this->assertSame(
            [$expectedSignerClass, $validator],
            [get_class($reflectionProperty->getValue($validator)), $factory->getCallbackValidator()]
        );
    }

    public function getCallbackValidatorSignerDataProvider(): array
    {
        $strongKey = openssl_pkey_get_details(
            openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072])
        )['key'];

        return [
            'An empty key list keeps the legacy checker' => [
                'responsesByUrl' => [
                    self::KEY_LIST_URL => '{"keys":[]}',
                    self::PUBLIC_KEY_URL => "-----BEGIN CERTIFICATE-----\nlegacy\n-----END CERTIFICATE-----",
                ],
                'expectedSignerClass' => WebToPay_Sign_SSOpenSslSignChecker::class,
            ],
            'A published key makes ss4 the only signature checked' => [
                'responsesByUrl' => [
                    self::KEY_LIST_URL => json_encode(
                        ['keys' => [['kid' => '2026-12', 'alg' => 'RS256', 'public_key' => $strongKey]]]
                    ),
                ],
                'expectedSignerClass' => WebToPay_Sign_SS4SignChecker::class,
            ],
        ];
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
        $factory = $this->createFactoryWithResponses($responsesByUrl);

        $this->expectException($expectedException);
        $this->expectExceptionMessage($expectedMessage);
        $factory->getCallbackValidator();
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
            'A key entry without a key id stops the check' => [
                'openSslAvailable' => true,
                'responsesByUrl' => [self::KEY_LIST_URL => '{"keys":[{"alg":"RS256","public_key":"k"}]}'],
                'expectedException' => WebToPayException::class,
                'expectedMessage' => 'Invalid entry in the callback signing key list',
            ],
            'Two entries with one key id stop the check' => [
                'openSslAvailable' => true,
                'responsesByUrl' => [
                    self::KEY_LIST_URL => '{"keys":[{"kid":"a","alg":"RS256","public_key":"k"},'
                        . '{"kid":"a","alg":"RS256","public_key":"k"}]}',
                ],
                'expectedException' => WebToPayException::class,
                'expectedMessage' => 'Invalid entry in the callback signing key list',
            ],
            'An empty key list and no legacy key stop the check' => [
                'openSslAvailable' => true,
                'responsesByUrl' => [self::KEY_LIST_URL => '{"keys":[]}', self::PUBLIC_KEY_URL => ''],
                'expectedException' => WebToPayException::class,
                'expectedMessage' => 'Cannot download public key from WebToPay website',
            ],
        ];
    }

    /**
     * @dataProvider getCallbackValidatorKeyListStatusDataProvider
     */
    public function testGetCallbackValidatorKeyListStatus(int $keyListStatus, string $expectedMessage)
    {
        $this->mockOpenSslAvailability(true);
        $factory = $this->createFactoryWithResponses(
            [self::KEY_LIST_URL => '<html>Not Found</html>'],
            $keyListStatus
        );

        $this->expectException(WebToPayException::class);
        $this->expectExceptionCode(WebToPayException::E_SERVICE);
        $this->expectExceptionMessage($expectedMessage);
        $factory->getCallbackValidator();
    }

    public function getCallbackValidatorKeyListStatusDataProvider(): array
    {
        return [
            'A missing key list names its URL and status' => [
                'keyListStatus' => 404,
                'expectedMessage' => 'Callback signing key list ' . self::KEY_LIST_URL . ' answered HTTP 404',
            ],
            'A failing key list server names its URL and status' => [
                'keyListStatus' => 503,
                'expectedMessage' => 'Callback signing key list ' . self::KEY_LIST_URL . ' answered HTTP 503',
            ],
            'A redirected key list names its URL and status' => [
                'keyListStatus' => 301,
                'expectedMessage' => 'Callback signing key list ' . self::KEY_LIST_URL . ' answered HTTP 301',
            ],
        ];
    }

    private function mockOpenSslAvailability(bool $available): void
    {
        $functionsMock = Mockery::mock('alias:' . WebToPay_Functions::class);
        $functionsMock->shouldReceive('function_exists')
            ->with('openssl_pkey_get_public')
            ->andReturn($available);
    }

    /**
     * @param array<string, string> $responsesByUrl
     */
    private function createFactoryWithResponses(array $responsesByUrl, int $keyListStatus = 200): WebToPay_Factory
    {
        $webClientMock = $this->createMock(WebToPay_WebClient::class);
        $webClientMock
            ->method('get')
            ->willReturnCallback(static function (string $url) use ($responsesByUrl): string {
                return $responsesByUrl[$url];
            });
        $webClientMock
            ->method('getWithStatus')
            ->with(self::KEY_LIST_URL)
            ->willReturn(['status' => $keyListStatus, 'content' => $responsesByUrl[self::KEY_LIST_URL] ?? '']);

        $factoryMock = $this->getMockBuilder(WebToPay_Factory::class)
            ->setConstructorArgs([['projectId' => 123, 'password' => 'abc']])
            ->onlyMethods(['getWebClient'])
            ->getMock();
        $factoryMock
            ->method('getWebClient')
            ->willReturn($webClientMock);

        return $factoryMock;
    }
}
