<?php
/**
 * PHP Library for WebToPay provided services.
 * Copyright (C) 2012 http://www.webtopay.com/
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU Lesser General Public License as published by the
 * Free Software Foundation, either version 3 of the License, or (at your
 * option) any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 *
 * @package    WebToPay
 * @author     EVP International
 * @license    http://www.gnu.org/licenses/lgpl.html
 * @link       http://www.webtopay.com/
 */


/**
 * Contains static methods for most used scenarios.
 */
class WebToPay {

    const LIBRARY_VERSION = '1.10.0';
    const PROTOCOL_VERSION = '4.0.0';
    const VERSION = self::PROTOCOL_VERSION;

    const STATUS_PAYMENT_CONFIRMED = '1';
    const STATUS_REFUND = '5';

    const LIBRARY_DIR = __DIR__;

    /**
     * Server URL where all requests should go.
     */
    const PAY_URL = 'https://bank.paysera.com/pay/';

    /**
     * Server URL where all non-lithuanian language requests should go.
     */
    const PAYSERA_PAY_URL = 'https://bank.paysera.com/pay/';

    /**
     * Server URL where we can get XML with payment method data.
     */
    const XML_URL = 'https://www.paysera.com/new/api/paymentMethods/';

    /**
     * SMS answer url.
     */
    const SMS_ANSWER_URL = 'https://bank.paysera.com/psms/respond/';

    /**
     * Builds request data array.
     *
     * This method checks all given data and generates correct request data
     * array or raises WebToPayException on failure.
     *
     * Possible keys:
     * https://developers.paysera.com/en/checkout/integrations/integration-specification
     *
     * @param  array $data Information about current payment request
     *
     * @return array
     *
     * @throws WebToPayException on data validation error
     */
    public static function buildRequest($data) {
        if (!isset($data['sign_password']) || !isset($data['projectid'])) {
            throw new WebToPayException('sign_password or projectid is not provided');
        }
        $password = $data['sign_password'];
        $projectId = $data['projectid'];
        unset($data['sign_password']);
        unset($data['projectid']);

        $factory = new WebToPay_Factory(array('projectId' => $projectId, 'password' => $password));
        $requestBuilder = $factory->getRequestBuilder();
        return $requestBuilder->buildRequest($data);
    }


    /**
     * Builds request and redirects user to payment window with generated request data
     *
     * Possible array keys are described here:
     * https://developers.paysera.com/en/checkout/integrations/integration-specification
     *
     * @param  array   $data Information about current payment request.
     * @param  boolean $exit if true, exits after sending Location header; default false
     *
     * @throws WebToPayException on data validation error
     */
    public static function redirectToPayment($data, $exit = false) {
        if (!isset($data['sign_password']) || !isset($data['projectid'])) {
            throw new WebToPayException('sign_password or projectid is not provided');
        }
        $password = $data['sign_password'];
        $projectId = $data['projectid'];
        unset($data['sign_password']);
        unset($data['projectid']);

        $factory = new WebToPay_Factory(array('projectId' => $projectId, 'password' => $password));
        $url = $factory->getRequestBuilder()
            ->buildRequestUrlFromData($data);

        if (headers_sent()) {
            echo '<script type="text/javascript">window.location = "' . addslashes($url) . '";</script>';
        } else {
            header("Location: $url", true);
        }
        printf(
            'Redirecting to <a href="%s">%s</a>. Please wait.',
            htmlentities($url, ENT_QUOTES, 'UTF-8'),
            htmlentities($url, ENT_QUOTES, 'UTF-8')
        );
        if ($exit) {
            exit();
        }
    }

    /**
     * Builds repeat request data array.
     *
     * This method checks all given data and generates correct request data
     * array or raises WebToPayException on failure.
     *
     * Method accepts single parameter $data of array type. All possible array
     * keys are described here:
     * https://developers.paysera.com/en/checkout/integrations/integration-specification
     *
     * @param  array $data Information about current payment request
     *
     * @return array
     *
     * @throws WebToPayException on data validation error
     */
    public static function buildRepeatRequest($data) {
        if (!isset($data['sign_password']) || !isset($data['projectid']) || !isset($data['orderid'])) {
            throw new WebToPayException('sign_password, projectid or orderid is not provided');
        }
        $password = $data['sign_password'];
        $projectId = $data['projectid'];
        $orderId = $data['orderid'];

        $factory = new WebToPay_Factory(array('projectId' => $projectId, 'password' => $password));
        $requestBuilder = $factory->getRequestBuilder();
        return $requestBuilder->buildRepeatRequest($orderId);
    }

    /**
     * Returns payment url. Argument is same as lang parameter in request data
     *
     * @param  string $language
     * @return string $url
     */
    public static function getPaymentUrl($language = 'LIT') {
       return (in_array($language, array('lt', 'lit', 'LIT')))
           ? self::PAY_URL
           : self::PAYSERA_PAY_URL;
    }

    /**
     * @param array $query
     * @param array $userData
     *
     * @return array
     *
     * @throws WebToPayException
     * @deprecated
     * @see WebToPay::validateAndParseData()
     */
    public static function checkResponse($query, $userData = array()) {
        $projectId = isset($userData['projectid']) ? $userData['projectid'] : null;
        $password = isset($userData['sign_password']) ? $userData['sign_password'] : null;
        $logFile = isset($userData['log']) ? $userData['log'] : null;
        $context = 'CALLBACK';

        try {
            if (isset($userData['signedOnly']) || array_key_exists('signedOnly', (array) $userData)) {
                throw new WebToPay_Exception_Configuration('checkResponse() expects the "signed_only" option, not "signedOnly"');
            }
            $signedOnly = isset($userData['signed_only']) || array_key_exists('signed_only', (array) $userData)
                ? $userData['signed_only']
                : false;
            $data = self::validateAndParseData($query, $projectId, $password, $signedOnly);
            if ($logFile) {
                $context .= self::formatLogIdentifiers($data, $data['type']);
            }
            if ($data['type'] === 'macro'
                && (!isset($data['status']) || $data['status'] !== self::STATUS_PAYMENT_CONFIRMED)
            ) {
                throw new WebToPayException('Expected status code 1', WebToPayException::E_DEPRECATED_USAGE);
            }

            if ($logFile) {
                self::log('OK', $context, $logFile);
            }
            return $data;

        } catch (WebToPayException $exception) {
            if ($logFile) {
                self::log('ERR', $context . ' ' . self::formatLogError($exception), $logFile);
            }
            throw $exception;
        }
    }

    /**
     * @param array   $query
     * @param integer $projectId
     * @param string  $password
     * @param boolean $signedOnly
     *
     * @return array{type:'macro',status:WebToPay::STATUS_PAYMENT_CONFIRMED,...}
     *     |array{type:'macro',status:WebToPay::STATUS_REFUND,refund_amount:string,refund_currency:string,refund_timestamp:string,...}
     *     |array{type:'macro'|'micro',status?:string,...}
     *
     * @throws WebToPayException
     */
    public static function validateAndParseData(array $query, $projectId, $password, $signedOnly = false) {
        $factory = new WebToPay_Factory(
            array('projectId' => $projectId, 'password' => $password, 'signedOnly' => $signedOnly)
        );
        return $factory->validateAndParseData($query);
    }

    /**
     * @param array $userData
     *
     * @throws WebToPayException
     * @throws WebToPay_Exception_Validation
     */
    public static function smsAnswer($userData) {
        if (!isset($userData['id']) || !isset($userData['msg']) || !isset($userData['sign_password'])) {
            throw new WebToPay_Exception_Validation('id, msg and sign_password are required');
        }

        $smsId = $userData['id'];
        $text = $userData['msg'];
        $password = $userData['sign_password'];
        $logFile = isset($userData['log']) ? $userData['log'] : null;
        $context = 'SMS ANSWER' . self::formatLogIdentifiers($userData, 'micro');

        try {

            $factory = new WebToPay_Factory(array('password' => $password));
            $factory->getSmsAnswerSender()->sendAnswer($smsId, $text);

            if ($logFile) {
                self::log('OK', $context, $logFile);
            }

        } catch (WebToPayException $e) {
            if ($logFile) {
                self::log('ERR', $context . ' ' . self::formatLogError($e), $logFile);
            }
            throw $e;
        }

    }


    /**
     * Gets available payment methods for project. Gets methods min and max amounts in specified currency.
     *
     * @param integer $projectId
     * @param string  $currency
     *
     * @return WebToPay_PaymentMethodList
     *
     * @throws WebToPayException
     */
    public static function getPaymentMethodList($projectId, $currency = 'EUR') {
        $factory = new WebToPay_Factory(array('projectId' => $projectId));
        return $factory->getPaymentMethodListProvider()->getPaymentMethodList($currency);
    }

    private static function formatLogIdentifiers(array $data, $type) {
        $fields = $type === 'macro' ? array('orderid', 'requestid', 'status') : array('id');
        $context = '';
        foreach ($fields as $field) {
            if (isset($data[$field]) && (is_string($data[$field]) || is_int($data[$field]))) {
                $value = str_replace(array("\r", "\n"), '', (string) $data[$field]);
                $context .= ' ' . $field . '=' . rawurlencode($value);
            }
        }
        return $context;
    }

    private static function formatLogError(WebToPayException $exception) {
        $message = $exception->getCode() === WebToPayException::E_SMS_ANSWER
            ? 'SMS answer failed'
            : $exception->getMessage();
        if ($exception->getPrevious() !== null
            && ($exception->getCode() === WebToPayException::E_SERVICE || $exception instanceof WebToPay_Exception_Configuration)
        ) {
            $message .= ' (' . $exception->getPrevious()->getMessage() . ')';
        }
        $message = str_replace(array("\r", "\n"), ' ', $message);
        return sprintf('%s (%d): %s', get_class($exception), $exception->getCode(), $message);
    }

    /**
     * Logs to file. Just skips logging if file is not writeable
     *
     * @param string $type
     * @param string $msg
     * @param string $logfile
     */
    protected static function log($type, $msg, $logfile) {
        $fp = @fopen($logfile, 'a');
        if (!$fp) {
            return;
        }

        $logline = array(
            $type,
            isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '-',
            date('[Y-m-d H:i:s O]'),
            'v' . self::LIBRARY_VERSION . ' protocol=' . self::PROTOCOL_VERSION . ':',
            $msg
        );

        $logline = implode(' ', $logline)."\n";
        fwrite($fp, $logline);
        fclose($fp);

        // clear big log file
        if (filesize($logfile) > 1024 * 1024 * pi()) {
            copy($logfile, $logfile.'.old');
            unlink($logfile);
        }
    }
}


