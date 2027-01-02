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
            'ec_p384' => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']),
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
            'An RS384 signature of the published key passes' => [
                'publishedKey' => 'rsa_3072',
                'publishedAlgorithm' => 'RS384',
                'signingKey' => 'rsa_3072',
                'signingDigest' => OPENSSL_ALGO_SHA384,
                'expectedResult' => true,
            ],
            'An RS512 signature of the published key passes' => [
                'publishedKey' => 'rsa_3072',
                'publishedAlgorithm' => 'RS512',
                'signingKey' => 'rsa_3072',
                'signingDigest' => OPENSSL_ALGO_SHA512,
                'expectedResult' => true,
            ],
            'An ES384 signature of the published key passes' => [
                'publishedKey' => 'ec_p384',
                'publishedAlgorithm' => 'ES384',
                'signingKey' => 'ec_p384',
                'signingDigest' => OPENSSL_ALGO_SHA384,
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
    public function testCheckSignRefusal(array $request, string $expectedMessage)
    {
        $checker = $this->createChecker('rsa_3072', 'RS256');

        try {
            $checker->checkSign($request);
            $this->fail('Expected a callback error');
        } catch (WebToPay_Exception_Callback $exception) {
            $this->assertSame($expectedMessage, $exception->getMessage());
            $this->assertSame(
                strpos($expectedMessage, 'Missing callback field: ss4') === 0,
                $exception->getCode() === WebToPayException::E_MISSING_SIGNATURE
            );
        }
    }

    public function checkSignRefusalDataProvider(): array
    {
        $legacyOnly = ['data' => self::DATA, 'ss1' => 'md5', 'ss2' => 'sha1', 'ss3' => 'sha256'];

        return [
            'A callback with only the old signatures is refused' => [
                'request' => $legacyOnly,
                'expectedMessage' => 'Missing callback field: ss4. Read Callback signatures in the README '
                    . 'before changing Used documentation version to 4.0.',
            ],
            'A callback without a key id is refused' => [
                'request' => $legacyOnly + ['ss4' => 'c2ln'],
                'expectedMessage' => 'Missing callback field: ss4_kid',
            ],
            'A signature sent as an array is refused' => [
                'request' => ['data' => self::DATA, 'ss4' => ['c2ln'], 'ss4_kid' => '2026-12'],
                'expectedMessage' => 'Invalid callback field: ss4',
            ],
            'An empty signature is refused' => [
                'request' => $legacyOnly + ['ss4' => ''],
                'expectedMessage' => 'Missing callback field: ss4. Read Callback signatures in the README '
                    . 'before changing Used documentation version to 4.0.',
            ],
            'Empty data is refused' => [
                'request' => ['data' => ''],
                'expectedMessage' => 'Invalid callback field: data',
            ],
            'Missing data is refused' => [
                'request' => [],
                'expectedMessage' => 'Missing callback field: data',
            ],
            'An unknown key id is refused' => [
                'request' => ['data' => self::DATA, 'ss4' => 'c2ln', 'ss4_kid' => '2025-01'],
                'expectedMessage' => 'Unknown callback signing key id: 2025-01',
            ],
        ];
    }

    public function testUnknownKeyHasADistinctErrorCode(): void
    {
        $checker = $this->createChecker('rsa_3072', 'RS256');
        $this->expectException(WebToPay_Exception_Callback::class);
        $this->expectExceptionCode(WebToPayException::E_UNKNOWN_KEY_ID);
        $checker->checkSign(['data' => self::DATA, 'ss4' => 'c2ln', 'ss4_kid' => 'unknown']);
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

    public function testInvalidEntriesDoNotDisableOtherKeys()
    {
        $valid = ['kid' => 'current', 'alg' => 'RS256', 'public_key' => $this->getPublicKey('rsa_3072')];
        $other = ['kid' => 'other'] + $valid;
        $signature = $this->sign('rsa_3072', OPENSSL_ALGO_SHA256);
        $request = ['data' => self::DATA, 'ss4' => $signature];
        $invalidEntries = [
            [$other, $other, $other],
            [['kid' => 'other'], $other],
            [$other, ['kid' => 'other']],
            [['kid' => 'other', 'alg' => 'RS256']],
            [['alg' => []] + $other],
            [['public_key' => 42] + $other],
            [['public_key' => 'file:///etc/hostname'] + $other],
            [['public_key' => '-----BEGIN PUBLIC KEY-----broken'] + $other],
            [['public_key' => $this->getPublicKey('rsa_2048')] + $other],
            [['alg' => 'HS256'] + $other],
            [['alg' => 'ES256'] + $other],
            [['alg' => 'ES256', 'public_key' => $this->getPublicKey('ec_p384')] + $other],
            [['alg' => 'ES384', 'public_key' => $this->getPublicKey('ec_p256')] + $other],
        ];

        foreach ($invalidEntries as $entries) {
            $this->assertInvalidKeyList(json_encode(['keys' => $entries]));
            $entries[] = ['kid' => 'bad:id'] + $valid;
            $entries[] = null;
            $entries[] = $valid;
            $checker = WebToPay_Sign_SS4SignChecker::createFromKeyList(json_encode(['keys' => $entries]), new WebToPay_Util());

            $this->assertTrue($checker->checkSign($request + ['ss4_kid' => 'current']));
            try {
                $checker->checkSign($request + ['ss4_kid' => 'other']);
                $this->fail('Expected a key list error');
            } catch (WebToPayException $exception) {
                $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
            }
        }
    }

    public function testKeysMustBeAJsonListWithAUsableKey()
    {
        $entry = ['kid' => 'current', 'alg' => 'RS256', 'public_key' => $this->getPublicKey('rsa_3072')];
        $this->assertInvalidKeyList('{"keys":[]}');
        $this->assertInvalidKeyList('{"keys":{}}');
        $this->assertInvalidKeyList(json_encode(['keys' => (object) [$entry]]));
        $this->assertInvalidKeyList(json_encode(['keys' => [['kid' => 'bad:id'] + $entry]]));
    }

    private function assertInvalidKeyList(string $json): void
    {
        try {
            WebToPay_Sign_SS4SignChecker::createFromKeyList($json, new WebToPay_Util());
            $this->fail('Expected a key list error');
        } catch (WebToPayException $exception) {
            $this->assertSame(WebToPayException::E_SERVICE, $exception->getCode());
        }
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
