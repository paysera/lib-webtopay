<?php

class WebToPay_Sign_SS4SignChecker implements WebToPay_Sign_SignCheckerInterface {

    const MINIMUM_RSA_BITS = 3072;

    const KEY_ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';

    const PEM_PUBLIC_KEY_PREFIX = '-----BEGIN PUBLIC KEY-----';

    /**
     * @var array
     */
    protected $keysById;

    /**
     * @var WebToPay_Util
     */
    protected $util;

    /**
     * @param array $keysById
     * @param WebToPay_Util $util
     */
    public function __construct(array $keysById, WebToPay_Util $util) {
        $this->keysById = $keysById;
        $this->util = $util;
    }

    /**
     * @param string $keyListJson
     * @param WebToPay_Util $util
     *
     * @return WebToPay_Sign_SS4SignChecker|null
     *
     * @throws WebToPayException
     */
    public static function createFromKeyList($keyListJson, WebToPay_Util $util) {
        if (!function_exists('json_decode')) {
            throw new WebToPay_Exception_Configuration(
                'The JSON extension is required to read the callback signing key list'
            );
        }
        if (!self::isKeyListShape($keyListJson)) {
            throw new WebToPayException('Cannot read the callback signing key list');
        }
        $keyList = json_decode($keyListJson, true);

        $keysById = array();
        foreach ($keyList['keys'] as $key) {
            if (!self::isValidKeyEntry($key) || isset($keysById[$key['kid']])) {
                throw new WebToPayException('Invalid entry in the callback signing key list');
            }
            $keysById[$key['kid']] = array('alg' => $key['alg'], 'public_key' => $key['public_key']);
        }

        return count($keysById) > 0 ? new self($keysById, $util) : null;
    }

    /**
     * @param array $request
     *
     * @return boolean
     *
     * @throws WebToPay_Exception_Callback
     */
    public function checkSign(array $request) {
        foreach (array('data', 'ss4', 'ss4_kid') as $field) {
            if (!isset($request[$field]) || !is_string($request[$field]) || $request[$field] === '') {
                throw new WebToPay_Exception_Callback(
                    'Not enough parameters in callback: ss4 and ss4_kid are required. '
                    . 'Set Used documentation version to 4.0 in your Paysera project settings'
                );
            }
        }

        if (!isset($this->keysById[$request['ss4_kid']])) {
            throw new WebToPay_Exception_Callback(
                preg_match(self::KEY_ID_PATTERN, $request['ss4_kid']) === 1
                    ? 'Unknown callback signing key id: ' . $request['ss4_kid']
                    : 'Malformed callback signing key id'
            );
        }
        $key = $this->keysById[$request['ss4_kid']];
        $signature = base64_decode(strtr($request['ss4'], '-_', '+/'), true);
        if ($signature === false) {
            return false;
        }

        $ok = openssl_verify(
            $request['data'],
            $signature,
            $this->loadPublicKey($key),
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
     * @param mixed $keyListJson
     *
     * @return boolean
     */
    protected static function isKeyListShape($keyListJson) {
        $keyList = is_string($keyListJson) ? json_decode($keyListJson) : null;

        return is_object($keyList) && property_exists($keyList, 'keys') && is_array($keyList->keys);
    }

    /**
     * @param mixed $key
     *
     * @return boolean
     */
    protected static function isValidKeyEntry($key) {
        return is_array($key)
            && isset($key['kid'], $key['alg'], $key['public_key'])
            && is_string($key['kid'])
            && is_string($key['alg'])
            && is_string($key['public_key'])
            && preg_match(self::KEY_ID_PATTERN, $key['kid']) === 1;
    }

    /**
     * @param array $key
     *
     * @return resource|OpenSSLAsymmetricKey
     *
     * @throws WebToPay_Exception_Callback
     */
    protected function loadPublicKey(array $key) {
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
