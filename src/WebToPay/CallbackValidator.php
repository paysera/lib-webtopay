<?php

declare(strict_types=1);

/**
 * Parses and validates callbacks
 */
class WebToPay_CallbackValidator
{
    private const SIGNATURE_FIELDS = ['ss1', 'ss2', 'ss3', 'ss4', 'ss4_kid'];

    protected WebToPay_Sign_SignCheckerInterface $signer;

    protected WebToPay_Util $util;

    protected int $projectId;

    protected ?string $password;

    protected bool $signedOnly = true;

    /**
     * Constructs object
     *
     * @param integer $projectId
     * @param WebToPay_Sign_SignCheckerInterface $signer
     * @param WebToPay_Util $util
     * @param string|null $password
     * @param bool $signedOnly
     */
    public function __construct(
        int $projectId,
        WebToPay_Sign_SignCheckerInterface $signer,
        WebToPay_Util $util,
        #[\SensitiveParameter]
        ?string $password = null,
        bool $signedOnly = true
    ) {
        $this->signer = $signer;
        $this->util = $util;
        $this->projectId = $projectId;
        $this->password = $password;
        $this->signedOnly = $signedOnly;
    }

    /**
     * @param array<string, mixed> $requestData
     * @throws WebToPay_Exception_Callback
     */
    public static function validateRequestFields(array $requestData): void
    {
        if (!isset($requestData['data'])) {
            throw new WebToPay_Exception_Callback('"data" parameter not found');
        }
        foreach (['data', ...self::SIGNATURE_FIELDS] as $field) {
            if (isset($requestData[$field]) && !is_string($requestData[$field])) {
                throw new WebToPay_Exception_Callback('Invalid callback field: ' . $field);
            }
        }
    }

    /**
     * @param array<string, mixed> $requestData
     * @throws WebToPay_Exception_Callback
     */
    public static function requirePayseraSignature(array $requestData): void
    {
        if (($requestData['ss4'] ?? '') === '' || ($requestData['ss4_kid'] ?? '') === '') {
            throw new WebToPay_Exception_Callback(
                'Only callbacks signed by Paysera are accepted. Forward ss4 and ss4_kid, or turn off "Send data encrypted" '
                . 'in the Paysera project settings',
                WebToPayException::E_MISSING_SIGNATURE
            );
        }
    }

    /**
     * @param array<string, mixed> $requestData
     * @return array<string, string>
     * @throws WebToPayException
     * @throws WebToPay_Exception_Callback
     */
    public function validateAndParseData(array $requestData): array
    {
        self::validateRequestFields($requestData);
        $data = $requestData['data'];

        if ($this->signedOnly) {
            self::requirePayseraSignature($requestData);
            $this->refusePasswordSigner();
            unset($requestData['ss1']);
        }

        if (self::hasSignatureField($requestData)) {
            if (!$this->signer->checkSign($requestData)) {
                throw new WebToPay_Exception_Callback(
                    sprintf(
                        'Invalid sign parameters, check $_GET length limit. Sign checker: %s',
                        get_class($this->signer)
                    )
                );
            }

            $queryString = $this->util->decodeSafeUrlBase64($data);
        } else {
            if ($this->password === null || $this->password === '') {
                throw new WebToPay_Exception_Configuration('You have to provide project password');
            }

            $queryString = $this->util->decryptGCM(
                $this->util->decodeSafeUrlBase64($data),
                $this->password
            );

            if (null === $queryString) {
                throw new WebToPay_Exception_Callback(
                    'Callback data decryption failed. No signature fields received. For signed callbacks forward ss4 and ss4_kid.',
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

        if (!isset($request['type']) || !in_array($request['type'], ['micro', 'macro'], true)) {
            $micro = (
                isset($request['to'])
                && isset($request['from'])
                && isset($request['sms'])
            );
            $request['type'] = $micro ? 'micro' : 'macro';
        }

        return $request;
    }

    /**
     * @param array<string, mixed> $requestData
     */
    public static function hasSignatureField(array $requestData): bool
    {
        foreach (self::SIGNATURE_FIELDS as $field) {
            if (isset($requestData[$field]) && $requestData[$field] !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws WebToPay_Exception_Configuration
     */
    private function refusePasswordSigner(): void
    {
        if ($this->signer instanceof WebToPay_Sign_SS1SignChecker) {
            throw new WebToPay_Exception_Configuration(
                'The ss1 sign checker relies on the project password and cannot prove that Paysera signed the callback'
            );
        }
    }

    /**
     * Checks data to have all the same parameters provided in expected array
     *
     * @param array<string, string> $data
     * @param array<string, string> $expected
     *
     * @throws WebToPayException
     */
    public function checkExpectedFields(array $data, array $expected): void
    {
        foreach ($expected as $key => $value) {
            $passedValue = $data[$key] ?? null;
            // there should be non-strict comparison here
            if ($passedValue != $value) {
                throw new WebToPayException(
                    sprintf('Field %s is not as expected (expected %s, got %s)', $key, $value, $passedValue)
                );
            }
        }
    }
}
