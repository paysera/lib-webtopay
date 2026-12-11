<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class WebToPay_Sign_SS4SignCheckerTest extends TestCase
{
    private const DATA = 'cHJvamVjdGlkPTEyMyZvcmRlcmlkPTE';

    /**
     * @var array<string, resource|OpenSSLAsymmetricKey>
     */
    private static array $privateKeys = [];

    public static function setUpBeforeClass(): void
    {
        self::$privateKeys = [
            'rsa_3072' => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]),
            'rsa_3072_other' => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]),
            'rsa_2048' => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]),
            'ec_p256' => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']),
        ];
    }

    /**
     * @dataProvider checkSignDataProvider
     */
    public function testCheckSign(
        string $publishedKey,
        string $publishedAlgorithm,
        string $signingKey,
        int $signingDigest,
        bool $expectedResult
    ) {
        $checker = $this->createChecker($publishedKey, $publishedAlgorithm);

        $this->assertSame(
            $expectedResult,
            $checker->checkSign([
                'data' => self::DATA,
                'ss2' => 'ignored',
                'ss3' => 'ignored',
                'ss4' => $this->sign($signingKey, $signingDigest),
                'ss4_kid' => '2026-12',
            ])
        );
    }

    public function checkSignDataProvider(): array
    {
        return [
            'An RS256 signature of the published key passes' => [
                'publishedKey' => 'rsa_3072',
                'publishedAlgorithm' => 'RS256',
                'signingKey' => 'rsa_3072',
                'signingDigest' => OPENSSL_ALGO_SHA256,
                'expectedResult' => true,
            ],
            'An ES256 signature of the published key passes' => [
                'publishedKey' => 'ec_p256',
                'publishedAlgorithm' => 'ES256',
                'signingKey' => 'ec_p256',
                'signingDigest' => OPENSSL_ALGO_SHA256,
                'expectedResult' => true,
            ],
            'A signature of another key fails' => [
                'publishedKey' => 'rsa_3072',
                'publishedAlgorithm' => 'RS256',
                'signingKey' => 'rsa_3072_other',
                'signingDigest' => OPENSSL_ALGO_SHA256,
                'expectedResult' => false,
            ],
            'A signature with another digest fails' => [
                'publishedKey' => 'rsa_3072',
                'publishedAlgorithm' => 'RS256',
                'signingKey' => 'rsa_3072',
                'signingDigest' => OPENSSL_ALGO_SHA1,
                'expectedResult' => false,
            ],
        ];
    }

    /**
     * @dataProvider checkSignRefusalDataProvider
     *
     * @param array<string, mixed> $request
     */
    public function testCheckSignRefusal(
        string $publishedKey,
        string $publishedAlgorithm,
        array $request,
        string $expectedMessage
    ) {
        $checker = $this->createChecker($publishedKey, $publishedAlgorithm);

        $this->expectException(WebToPay_Exception_Callback::class);
        $this->expectExceptionMessage($expectedMessage);
        $checker->checkSign($request);
    }

    public function checkSignRefusalDataProvider(): array
    {
        $legacyOnly = ['data' => self::DATA, 'ss1' => 'md5', 'ss2' => 'sha1', 'ss3' => 'sha256'];

        return [
            'A callback with only the old signatures is refused' => [
                'publishedKey' => 'rsa_3072',
                'publishedAlgorithm' => 'RS256',
                'request' => $legacyOnly,
                'expectedMessage' => 'ss4 and ss4_kid are required',
            ],
            'A callback without a key id is refused' => [
                'publishedKey' => 'rsa_3072',
                'publishedAlgorithm' => 'RS256',
                'request' => $legacyOnly + ['ss4' => 'c2ln'],
                'expectedMessage' => 'ss4 and ss4_kid are required',
            ],
            'A signature sent as an array is refused' => [
                'publishedKey' => 'rsa_3072',
                'publishedAlgorithm' => 'RS256',
                'request' => ['data' => self::DATA, 'ss4' => ['c2ln'], 'ss4_kid' => '2026-12'],
                'expectedMessage' => 'ss4 and ss4_kid are required',
            ],
            'An unknown key id is refused' => [
                'publishedKey' => 'rsa_3072',
                'publishedAlgorithm' => 'RS256',
                'request' => ['data' => self::DATA, 'ss4' => 'c2ln', 'ss4_kid' => '2025-01'],
                'expectedMessage' => 'Unknown callback signing key id: 2025-01',
            ],
            'A published RSA-2048 key is refused' => [
                'publishedKey' => 'rsa_2048',
                'publishedAlgorithm' => 'RS256',
                'request' => ['data' => self::DATA, 'ss4' => 'c2ln', 'ss4_kid' => '2026-12'],
                'expectedMessage' => 'Callback signing key does not match its algorithm RS256',
            ],
            'A key published with an unknown algorithm is refused' => [
                'publishedKey' => 'rsa_3072',
                'publishedAlgorithm' => 'HS256',
                'request' => ['data' => self::DATA, 'ss4' => 'c2ln', 'ss4_kid' => '2026-12'],
                'expectedMessage' => 'Callback signing key does not match its algorithm HS256',
            ],
            'An RSA key published as ES256 is refused' => [
                'publishedKey' => 'rsa_3072',
                'publishedAlgorithm' => 'ES256',
                'request' => ['data' => self::DATA, 'ss4' => 'c2ln', 'ss4_kid' => '2026-12'],
                'expectedMessage' => 'Callback signing key does not match its algorithm ES256',
            ],
        ];
    }

    public function testCheckSignKeepsAMalformedKeyIdOutOfTheMessage()
    {
        $checker = $this->createChecker('rsa_3072', 'RS256');

        try {
            $checker->checkSign([
                'data' => self::DATA,
                'ss4' => 'c2ln',
                'ss4_kid' => '<script>alert(1)</script>',
            ]);
            $this->fail('A malformed key id must be refused');
        } catch (WebToPay_Exception_Callback $exception) {
            $this->assertStringNotContainsString('<', $exception->getMessage());
            $this->assertSame('Malformed callback signing key id', $exception->getMessage());
        }
    }

    public function testCheckSignUsesTheKeyNamedByTheKeyId()
    {
        $checker = $this->createCheckerForKeys([
            '2026-12' => ['rsa_3072', 'RS256'],
            '2027-06' => ['rsa_3072_other', 'RS256'],
        ]);
        $signedBySecondKey = ['data' => self::DATA, 'ss4' => $this->sign('rsa_3072_other', OPENSSL_ALGO_SHA256)];

        $this->assertTrue($checker->checkSign($signedBySecondKey + ['ss4_kid' => '2027-06']));
        $this->assertFalse($checker->checkSign($signedBySecondKey + ['ss4_kid' => '2026-12']));
    }

    public function testCheckSignFailsWhenDataChangedAfterSigning()
    {
        $checker = $this->createChecker('rsa_3072', 'RS256');

        $this->assertFalse($checker->checkSign([
            'data' => base64_encode('projectid=123&orderid=2'),
            'ss4' => $this->sign('rsa_3072', OPENSSL_ALGO_SHA256),
            'ss4_kid' => '2026-12',
        ]));
    }

    public function testAKeyThatIsNotPemRefusesOnlyItsOwnKeyId()
    {
        $checker = WebToPay_Sign_SS4SignChecker::createFromKeyList(
            json_encode(['keys' => [
                ['kid' => '2026-12', 'alg' => 'RS256', 'public_key' => $this->getPublicKey('rsa_3072')],
                ['kid' => '2027-06', 'alg' => 'RS256', 'public_key' => 'file:///etc/hostname'],
            ]]),
            new WebToPay_Util()
        );
        $signature = $this->sign('rsa_3072', OPENSSL_ALGO_SHA256);

        $this->assertTrue($checker->checkSign(['data' => self::DATA, 'ss4' => $signature, 'ss4_kid' => '2026-12']));
        $this->expectException(WebToPay_Exception_Callback::class);
        $this->expectExceptionMessage('Callback signing key is not a PEM public key');
        $checker->checkSign(['data' => self::DATA, 'ss4' => $signature, 'ss4_kid' => '2027-06']);
    }

    public function testCreateFromEmptyKeyListKeepsTheLegacyChecker()
    {
        $this->assertNull(WebToPay_Sign_SS4SignChecker::createFromKeyList('{"keys":[]}', new WebToPay_Util()));
    }

    private function createChecker(string $publishedKey, string $publishedAlgorithm): WebToPay_Sign_SS4SignChecker
    {
        return $this->createCheckerForKeys(['2026-12' => [$publishedKey, $publishedAlgorithm]]);
    }

    /**
     * @param array<string, array{string, string}> $keysById
     */
    private function createCheckerForKeys(array $keysById): WebToPay_Sign_SS4SignChecker
    {
        $keys = [];
        foreach ($keysById as $keyId => [$keyName, $algorithm]) {
            $keys[] = ['kid' => (string) $keyId, 'alg' => $algorithm, 'public_key' => $this->getPublicKey($keyName)];
        }

        return WebToPay_Sign_SS4SignChecker::createFromKeyList(json_encode(['keys' => $keys]), new WebToPay_Util());
    }

    private function getPublicKey(string $keyName): string
    {
        return openssl_pkey_get_details(self::$privateKeys[$keyName])['key'];
    }

    private function sign(string $keyName, int $digest): string
    {
        openssl_sign(self::DATA, $signature, self::$privateKeys[$keyName], $digest);

        return strtr(base64_encode($signature), ['+' => '-', '/' => '_']);
    }
}
