<?php

declare(strict_types=1);

/**
 * @since 4.0.0
 */
class WebToPay_Sign_SS4SignChecker implements WebToPay_Sign_SignCheckerInterface
{
    public const RSA_ALGORITHMS = [
        'RS256' => OPENSSL_ALGO_SHA256,
        'RS384' => OPENSSL_ALGO_SHA384,
        'RS512' => OPENSSL_ALGO_SHA512,
    ];

    public const EC_ALGORITHMS = [
        'ES256' => [OPENSSL_ALGO_SHA256, 'prime256v1'],
        'ES384' => [OPENSSL_ALGO_SHA384, 'secp384r1'],
    ];

    protected const MINIMUM_RSA_BITS = 3072;

    protected const KEY_ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';

    protected const PEM_PUBLIC_KEY_PREFIX = '-----BEGIN PUBLIC KEY-----';

    /**
     * @var array<string, array{alg: string, public_key: string}>
     */
    protected array $keysById;

    protected WebToPay_Util $util;

    /**
     * @param array<string, array{alg: string, public_key: string}> $keysById
     */
    public function __construct(array $keysById, WebToPay_Util $util)
    {
        $this->keysById = $keysById;
        $this->util = $util;
    }

    /**
     * @throws WebToPayException
     */
    public static function createFromKeyList(string $keyListJson, WebToPay_Util $util): ?self
    {
        $keyList = json_decode($keyListJson, true);
        if (!is_array($keyList) || !array_key_exists('keys', $keyList) || !is_array($keyList['keys'])) {
            throw new WebToPayException('Cannot read the callback signing key list');
        }

        $keysById = [];
        foreach ($keyList['keys'] as $key) {
            if (
                !is_array($key)
                || !is_string($key['kid'] ?? null)
                || !is_string($key['alg'] ?? null)
                || !is_string($key['public_key'] ?? null)
                || preg_match(self::KEY_ID_PATTERN, $key['kid']) !== 1
                || isset($keysById[$key['kid']])
            ) {
                throw new WebToPayException('Invalid entry in the callback signing key list');
            }
            $keysById[$key['kid']] = ['alg' => $key['alg'], 'public_key' => $key['public_key']];
        }

        return count($keysById) > 0 ? new self($keysById, $util) : null;
    }

    /**
     * @param array<string, mixed> $request
     *
     * @throws WebToPay_Exception_Callback
     */
    public function checkSign(array $request): bool
    {
        foreach (['data', 'ss4', 'ss4_kid'] as $field) {
            if (!isset($request[$field]) || !is_string($request[$field]) || $request[$field] === '') {
                throw new WebToPay_Exception_Callback(
                    'Not enough parameters in callback: ss4 and ss4_kid are required. '
                    . 'Set Used documentation version to 4.0 in your Paysera project settings'
                );
            }
        }

        $key = $this->keysById[$request['ss4_kid']] ?? null;
        if ($key === null) {
            throw new WebToPay_Exception_Callback(
                preg_match(self::KEY_ID_PATTERN, $request['ss4_kid']) === 1
                    ? 'Unknown callback signing key id: ' . $request['ss4_kid']
                    : 'Malformed callback signing key id'
            );
        }

        $ok = openssl_verify(
            $request['data'],
            $this->util->decodeSafeUrlBase64($request['ss4']),
            $this->loadPublicKey($key),
            $this->getAlgorithm($key['alg'])
        );

        return $ok === 1;
    }

    /**
     * @param array{alg: string, public_key: string} $key
     *
     * @return resource|OpenSSLAsymmetricKey
     *
     * @throws WebToPay_Exception_Callback
     */
    protected function loadPublicKey(array $key)
    {
        if (strpos($key['public_key'], self::PEM_PUBLIC_KEY_PREFIX) !== 0) {
            throw new WebToPay_Exception_Callback('Callback signing key is not a PEM public key');
        }
        $publicKey = openssl_pkey_get_public($key['public_key']);
        $details = $publicKey !== false ? openssl_pkey_get_details($publicKey) : false;
        if ($details === false || !$this->matchesAlgorithm($details, $key['alg'])) {
            throw new WebToPay_Exception_Callback('Callback signing key does not match its algorithm ' . $key['alg']);
        }

        return $publicKey;
    }

    /**
     * @param array<string, mixed> $details
     */
    protected function matchesAlgorithm(array $details, string $algorithm): bool
    {
        if (isset(self::RSA_ALGORITHMS[$algorithm])) {
            return $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= self::MINIMUM_RSA_BITS;
        }

        if (isset(self::EC_ALGORITHMS[$algorithm])) {
            return $details['type'] === OPENSSL_KEYTYPE_EC
                && ($details['ec']['curve_name'] ?? null) === self::EC_ALGORITHMS[$algorithm][1];
        }

        return false;
    }

    protected function getAlgorithm(string $algorithm): int
    {
        return self::RSA_ALGORITHMS[$algorithm] ?? self::EC_ALGORITHMS[$algorithm][0];
    }
}
