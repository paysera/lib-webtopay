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
     * @var array<string, array{alg: string, public_key: resource|OpenSSLAsymmetricKey}|null>
     */
    protected array $keysById = [];

    protected WebToPay_Util $util;

    /**
     * @param array<string, array<string, mixed>> $keysById
     */
    public function __construct(array $keysById, WebToPay_Util $util)
    {
        $this->util = $util;
        foreach ($keysById as $keyId => $key) {
            $publicKey = $this->loadPublicKey($key);
            $this->keysById[$keyId] = $publicKey === false
                ? null
                : ['alg' => $key['alg'], 'public_key' => $publicKey];
        }
    }

    /**
     * @throws WebToPayException
     */
    public static function createFromKeyList(string $keyListJson, WebToPay_Util $util): self
    {
        $keyList = json_decode($keyListJson);
        if (!is_object($keyList) || !is_array($keyList->keys ?? null)) {
            throw new WebToPayException('Cannot read the callback signing key list', WebToPayException::E_SERVICE);
        }

        $keysById = [];
        foreach ($keyList->keys as $key) {
            if (!is_string($key->kid ?? null) || preg_match(self::KEY_ID_PATTERN, $key->kid) !== 1) {
                continue;
            }
            $keysById[$key->kid] = isset($keysById[$key->kid]) ? [] : (array) $key;
        }

        $checker = new self($keysById, $util);
        if (!array_filter($checker->keysById)) {
            throw new WebToPayException('No usable key in the callback signing key list', WebToPayException::E_SERVICE);
        }

        return $checker;
    }

    /**
     * @param array<string, mixed> $request
     *
     * @throws WebToPayException
     */
    public static function decodeSignature(array $request, WebToPay_Util $util): string
    {
        foreach (['data', 'ss4', 'ss4_kid'] as $field) {
            if (!isset($request[$field]) || ($field !== 'data' && $request[$field] === '')) {
                $message = 'Missing callback field: ' . $field;
                if ($field === 'ss4') {
                    $message .= '. Read Callback signatures in the README before changing Used documentation version to 4.0.';
                }
                throw new WebToPay_Exception_Callback(
                    $message,
                    $field === 'data' ? 0 : WebToPayException::E_MISSING_SIGNATURE
                );
            }
            if (!is_string($request[$field]) || $request[$field] === '') {
                throw new WebToPay_Exception_Callback('Invalid callback field: ' . $field);
            }
        }

        if (preg_match(self::KEY_ID_PATTERN, $request['ss4_kid']) !== 1) {
            throw new WebToPay_Exception_Callback('Malformed callback signing key id');
        }

        return preg_match('/\s/', $request['ss4']) ? '' : $util->decodeSafeUrlBase64($request['ss4']);
    }

    /**
     * @param array<string, mixed> $request
     */
    public function checkSign(array $request): bool
    {
        $signature = self::decodeSignature($request, $this->util);
        if ($signature === '') {
            return false;
        }
        $key = $this->keysById[$request['ss4_kid']] ?? null;
        if ($key === null) {
            if (array_key_exists($request['ss4_kid'], $this->keysById)) {
                throw new WebToPayException('Unusable callback signing key', WebToPayException::E_SERVICE);
            }
            throw new WebToPay_Exception_Callback(
                'Unknown callback signing key id: ' . $request['ss4_kid'],
                WebToPayException::E_UNKNOWN_KEY_ID
            );
        }

        $ok = openssl_verify(
            $request['data'],
            $signature,
            $key['public_key'],
            $this->getAlgorithm($key['alg'])
        );

        return $ok === 1;
    }

    /**
     * @param array<string, mixed> $key
     *
     * @return resource|OpenSSLAsymmetricKey|false
     */
    protected function loadPublicKey(array $key)
    {
        if (
            !is_string($key['alg'] ?? null)
            || !is_string($key['public_key'] ?? null)
            || strpos($key['public_key'], self::PEM_PUBLIC_KEY_PREFIX) !== 0
        ) {
            return false;
        }
        $publicKey = openssl_pkey_get_public($key['public_key']);
        $details = $publicKey !== false ? openssl_pkey_get_details($publicKey) : false;
        if ($details === false || !$this->matchesAlgorithm($details, $key['alg'])) {
            return false;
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
