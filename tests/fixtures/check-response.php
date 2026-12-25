<?php

if (PHP_SAPI !== 'cli') {
    exit;
}
$dir = $argv[1];
require $dir . '/includes.php';
$key = openssl_pkey_new(array('private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
$public = openssl_pkey_get_details($key);
$entry = array('kid' => 'test', 'alg' => 'RS256', 'public_key' => $public['key']);
file_put_contents($dir . '/callback-signing-keys.json', json_encode(array('keys' => array($entry))));
$options = array('projectid' => 123, 'sign_password' => 'private', 'log' => $dir . '/events.log');
$payment = array('type' => 'macro', 'orderid' => 7, 'requestid' => 8);
$util = new WebToPay_Util();
foreach (array(
    $payment + array('status' => 1),
    $payment + array('status' => 5, 'refund_amount' => '0.25', 'refund_currency' => 'EUR'),
    $payment + array('status' => 0),
    $payment,
    array('type' => 'micro', 'id' => 'sms-123', 'sms' => 'private'),
) as $fields) {
    $data = $util->encodeSafeUrlBase64(http_build_query($fields + array('projectid' => 123)));
    if (!openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA256)) {
        exit(1);
    }
    $query = array('data' => $data, 'ss4' => $util->encodeSafeUrlBase64($signature), 'ss4_kid' => 'test');
    try {
        $result = WebToPay::checkResponse($query, $options);
        echo $result['type'] === 'micro' ? $result['id'] : $result['status'], "\n";
    } catch (WebToPayException $exception) {
        if ($exception->getCode() !== WebToPayException::E_DEPRECATED_USAGE) {
            throw $exception;
        }
        echo $exception->getCode(), "\n";
    }
}
