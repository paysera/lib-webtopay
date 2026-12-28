<?php

/**
 * Parses and validates callbacks
 */
class WebToPay_CallbackValidator {

    /**
     * @var WebToPay_Sign_SignCheckerInterface
     */
    protected $signer;

    /**
     * @var WebToPay_Util
     */
    protected $util;

    /**
     * @var integer
     */
    protected $projectId;

    /**
     * @var string|null
     */
    protected $password;

    /**
     * @var boolean
     */
    protected $signedOnly = false;

    /**
     * Constructs object
     *
     * @param integer $projectId
     * @param WebToPay_Sign_SignCheckerInterface $signer
     * @param WebToPay_Util $util
     * @param string|null $password
     * @param boolean $signedOnly
     */
    public function __construct(
        $projectId,
        WebToPay_Sign_SignCheckerInterface $signer,
        WebToPay_Util $util,
        $password = null,
        $signedOnly = false
    ) {
        $this->signer = $signer;
        $this->util = $util;
        $this->projectId = $projectId;
        $this->password = $password;
        $this->signedOnly = $signedOnly !== false;
    }

    public static function preflight(array $query, $signedOnly = false) {
        self::validateRequestFields($query);
        if (self::hasSignatureField($query) && WebToPay_Sign_SS4SignChecker::decodeSignature($query) === false) {
            throw new WebToPay_Exception_Callback('Invalid callback field: ss4');
        }
        if ($signedOnly) {
            self::requirePayseraSignature($query);
        }
    }

    public static function requirePayseraSignature(array $requestData) {
        foreach (array('ss4', 'ss4_kid') as $field) {
            if (!isset($requestData[$field]) || $requestData[$field] === '') {
                throw new WebToPay_Exception_Callback(
                    'Only callbacks signed by Paysera are accepted. Forward ss4 and ss4_kid, or turn off "Send data encrypted" '
                    . 'in the Paysera project settings',
                    WebToPayException::E_MISSING_SIGNATURE
                );
            }
        }
    }

    public static function validateRequestFields(array $requestData) {
        if (!isset($requestData['data'])) {
            throw new WebToPay_Exception_Callback('"data" parameter not found');
        }
        foreach (array('data', 'ss1', 'ss2', 'ss3', 'ss4', 'ss4_kid') as $field) {
            if (isset($requestData[$field]) && !is_string($requestData[$field])) {
                throw new WebToPay_Exception_Callback('"' . $field . '" parameter must be a string');
            }
        }
        if ($requestData['data'] === '') {
            throw new WebToPay_Exception_Callback('"data" parameter is empty');
        }
    }

    public static function hasSignatureField(array $requestData) {
        foreach (array('ss1', 'ss2', 'ss3', 'ss4', 'ss4_kid') as $field) {
            if (isset($requestData[$field]) && $requestData[$field] !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{type:'macro',status:WebToPay::STATUS_PAYMENT_CONFIRMED,...}
     *     |array{type:'macro',status:WebToPay::STATUS_REFUND,refund_amount:string,refund_currency:string,refund_timestamp:string,...}
     *     |array{type:'macro'|'micro',status?:string,...}
     */
    public function validateAndParseData(array $requestData) {
        self::validateRequestFields($requestData);
        $data = $requestData['data'];

        if ($this->signedOnly) {
            self::requirePayseraSignature($requestData);
            $this->refusePasswordSigner();
            unset($requestData['ss1']);
        }

        if (self::hasSignatureField($requestData)) {
            if (!$this->signer->checkSign($requestData)) {
                throw new WebToPay_Exception_Callback('Invalid sign parameters, check $_GET length limit');
            }

            $queryString = $this->util->decodeSafeUrlBase64($data);
        } else {
            if (null === $this->password || '' === (string) $this->password) {
                throw new WebToPay_Exception_Configuration(
                    'No signature fields received. Encrypted callbacks require a project password.'
                );
            }

            $queryString = $this->util->decryptGCM(
                $this->util->decodeSafeUrlBase64($data),
                $this->password
            );

            if (null === $queryString) {
                throw new WebToPay_Exception_Callback(
                    'No signature fields received. Callback data decryption failed.',
                    WebToPayException::E_DECRYPTION
                );
            }
        }
        $request = $this->util->parseHttpQuery($queryString);

        if (!isset($request['projectid'])) {
            throw new WebToPay_Exception_Callback(
                'Project ID not provided in callback',
                WebToPayException::E_INVALID
            );
        }

        if ((string) $request['projectid'] !== (string) $this->projectId) {
            throw new WebToPay_Exception_Callback(
                sprintf('Bad projectid: %s, should be: %s', $request['projectid'], $this->projectId),
                WebToPayException::E_INVALID
            );
        }

        if (!isset($request['type']) || !in_array($request['type'], array('micro', 'macro'))) {
            $micro = (
                isset($request['to'])
                && isset($request['from'])
                && isset($request['sms'])
            );
            $request['type'] = $micro ? 'micro' : 'macro';
        }

        return $request;
    }

    private function refusePasswordSigner() {
        if ($this->signer instanceof WebToPay_Sign_SS1SignChecker) {
            throw new WebToPay_Exception_Configuration(
                'The ss1 sign checker relies on the project password and cannot prove that Paysera signed the callback'
            );
        }
    }

    /**
     * Checks data to have all the same parameters provided in expected array
     *
     * @param array $data
     * @param array $expected
     *
     * @throws WebToPayException
     */
    public function checkExpectedFields(array $data, array $expected) {
        foreach ($expected as $key => $value) {
            $passedValue = isset($data[$key]) ? $data[$key] : null;
            if ($passedValue != $value) {
                throw new WebToPayException(
                    sprintf('Field %s is not as expected (expected %s, got %s)', $key, $value, $passedValue)
                );
            }
        }
    }
}
