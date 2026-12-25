<?php

class WebToPay_Sign_SS4SignChecker implements WebToPay_Sign_SignCheckerInterface {

    const MINIMUM_RSA_BITS = 3072;

    const KEY_ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';

    const PEM_PUBLIC_KEY_PREFIX = '-----BEGIN PUBLIC KEY-----';

    /**
     * @var array
     */
    protected $keysById = array();

    private $savedListModifiedAt;

    /**
     * @var WebToPay_Util
     */
    protected $util;

    /**
     * @param array $keysById
     * @param WebToPay_Util $util
     */
    public function __construct(array $keysById, WebToPay_Util $util) {
        $this->util = $util;
        foreach ($keysById as $keyId => $key) {
            $publicKey = $this->loadPublicKey($key);
            $this->keysById[$keyId] = $publicKey === false
                ? null
                : array('alg' => $key['alg'], 'public_key' => $publicKey);
        }
    }

    /**
     * @param string $keyListJson
     * @param WebToPay_Util $util
     * @param int|null $savedListModifiedAt
     *
     * @return WebToPay_Sign_SS4SignChecker
     *
     * @throws WebToPayException
     */
    public static function createFromKeyList($keyListJson, WebToPay_Util $util, $savedListModifiedAt = null) {
        if (!function_exists('json_decode')) {
            throw new WebToPay_Exception_Configuration(
                'The JSON extension is required to read the callback signing key list'
            );
        }
        $keyList = is_string($keyListJson) ? json_decode($keyListJson) : null;
        if (!is_object($keyList) || !isset($keyList->keys) || !is_array($keyList->keys)) {
            throw new WebToPayException('Cannot read the callback signing key list', WebToPayException::E_SERVICE);
        }

        $keysById = array();
        foreach ($keyList->keys as $key) {
            if (!isset($key->kid) || !is_string($key->kid) || preg_match(self::KEY_ID_PATTERN, $key->kid) !== 1) {
                continue;
            }
            $keysById[$key->kid] = isset($keysById[$key->kid]) ? array() : (array) $key;
        }

        $checker = new self($keysById, $util);
        $checker->savedListModifiedAt = $savedListModifiedAt;
        if (!array_filter($checker->keysById)) {
            throw new WebToPayException('No usable key in the callback signing key list', WebToPayException::E_SERVICE);
        }

        return $checker;
    }

    /**
     * @param array $request
     *
     * @return string|false
     *
     * @throws WebToPayException
     */
    public static function decodeSignature(array $request) {
        foreach (array('data', 'ss4', 'ss4_kid') as $field) {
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
        if (preg_match('/\s/', $request['ss4'])) {
            return false;
        }
        $signature = base64_decode(strtr($request['ss4'], '-_', '+/'), true);
        return $signature === '' ? false : $signature;
    }

    public function checkSign(array $request) {
        $signature = self::decodeSignature($request);
        if ($signature === false) {
            return false;
        }
        if (!isset($this->keysById[$request['ss4_kid']])) {
            if (array_key_exists($request['ss4_kid'], $this->keysById)) {
                throw new WebToPayException('Unusable callback signing key', WebToPayException::E_SERVICE);
            }
            $message = 'Unknown callback signing key id: ' . $request['ss4_kid'];
            if (is_int($this->savedListModifiedAt)) {
                $message .= '. Saved list last modified ' . max(0, time() - $this->savedListModifiedAt)
                    . ' seconds ago. Check the published list and replace the saved file if stale.';
            }
            throw new WebToPay_Exception_Callback($message, WebToPayException::E_UNKNOWN_KEY_ID);
        }
        $key = $this->keysById[$request['ss4_kid']];

        $ok = openssl_verify(
            $request['data'],
            $signature,
            $key['public_key'],
            $this->getAlgorithm($key['alg'])
        );

        return $ok === 1;
    }

    /**
     * @return array
     */
    public static function getRsaAlgorithms() {
        return array(
            'RS256' => 'sha256',
            'RS384' => 'sha384',
            'RS512' => 'sha512',
        );
    }

    /**
     * @return array
     */
    public static function getEcAlgorithms() {
        return array(
            'ES256' => array('sha256', 'prime256v1'),
            'ES384' => array('sha384', 'secp384r1'),
        );
    }

    /**
     * @param array $key
     *
     * @return resource|OpenSSLAsymmetricKey|false
     */
    protected function loadPublicKey(array $key) {
        if (
            !isset($key['alg'], $key['public_key'])
            || !is_string($key['alg'])
            || !is_string($key['public_key'])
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
     * @param array $details
     * @param string $algorithm
     *
     * @return boolean
     */
    protected function matchesAlgorithm(array $details, $algorithm) {
        $rsaAlgorithms = self::getRsaAlgorithms();
        if (isset($rsaAlgorithms[$algorithm])) {
            return $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= self::MINIMUM_RSA_BITS;
        }

        $ecAlgorithms = self::getEcAlgorithms();
        if (isset($ecAlgorithms[$algorithm])) {
            return defined('OPENSSL_KEYTYPE_EC')
                && $details['type'] === OPENSSL_KEYTYPE_EC
                && $this->isOnCurve($details, $ecAlgorithms[$algorithm][1]);
        }

        return false;
    }

    /**
     * @param array $details
     * @param string $curve
     *
     * @return boolean
     */
    protected function isOnCurve(array $details, $curve) {
        if (isset($details['ec']['curve_name'])) {
            return $details['ec']['curve_name'] === $curve;
        }

        $curveObjectIds = array(
            'prime256v1' => '06082a8648ce3d030107',
            'secp384r1' => '06052b81040022',
        );
        $algorithm = $this->readSubjectPublicKeyAlgorithm(
            (string) base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $details['key']))
        );

        return isset($curveObjectIds[$curve])
            && $algorithm === '06072a8648ce3d0201' . $curveObjectIds[$curve];
    }

    /**
     * @param string $der
     *
     * @return string|null
     */
    protected function readSubjectPublicKeyAlgorithm($der) {
        $offset = 0;
        if ($this->readDerSequenceLength($der, $offset) === null) {
            return null;
        }
        $length = $this->readDerSequenceLength($der, $offset);
        if ($length === null || strlen($der) < $offset + $length) {
            return null;
        }

        return bin2hex(substr($der, $offset, $length));
    }

    /**
     * @param string $der
     * @param integer $offset
     *
     * @return integer|null
     */
    protected function readDerSequenceLength($der, &$offset) {
        if (strlen($der) < $offset + 2 || ord($der[$offset]) !== 0x30) {
            return null;
        }
        $length = ord($der[$offset + 1]);
        $offset += 2;
        if ($length < 0x80) {
            return $length;
        }
        $lengthBytes = $length - 0x80;
        if ($lengthBytes < 1 || $lengthBytes > 2 || strlen($der) < $offset + $lengthBytes) {
            return null;
        }
        $length = 0;
        for ($i = 0; $i < $lengthBytes; $i++) {
            $length = ($length << 8) | ord($der[$offset++]);
        }

        return $length;
    }

    /**
     * @param string $algorithm
     *
     * @return string
     */
    protected function getAlgorithm($algorithm) {
        $rsaAlgorithms = self::getRsaAlgorithms();
        if (isset($rsaAlgorithms[$algorithm])) {
            return $rsaAlgorithms[$algorithm];
        }
        $ecAlgorithms = self::getEcAlgorithms();

        return $ecAlgorithms[$algorithm][0];
    }
}
