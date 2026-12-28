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
$encrypted = array('data' => 'AAAA');
$modes = array(true);
if (PHP_VERSION_ID >= 70100) {
    $iv = openssl_random_pseudo_bytes(12);
    $text = openssl_encrypt('projectid=123&status=1', 'aes-256-gcm', 'private', OPENSSL_RAW_DATA, $iv, $tag);
    $encrypted = array('data' => $util->encodeSafeUrlBase64($iv . $text . $tag));
    $modes = array(false, true);
}
$data = $util->encodeSafeUrlBase64('projectid=123&status=1');
openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA256);
$signed = array('data' => $data, 'ss4' => $util->encodeSafeUrlBase64($signature), 'ss4_kid' => 'test');
$signedOnlyOptions = array('signed_only' => true, 'log' => $dir . '/signed-only.log') + $options;
$result = WebToPay::validateAndParseData($signed, 123, 'private', true);
echo $result['status'], "\n";
$result = WebToPay::checkResponse($signed, $signedOnlyOptions);
echo $result['status'], "\n";
foreach (array($signedOnlyOptions, array('signedOnly' => true) + $options, array('signed_only' => 'yes') + $options) as $userData) {
    try {
        WebToPay::checkResponse($encrypted, array('log' => $dir . '/signed-only.log') + $userData);
        echo "accepted\n";
    } catch (WebToPayException $exception) {
        echo get_class($exception), "\n";
    }
}
foreach (file($dir . '/signed-only.log') as $entry) {
    echo substr($entry, 0, 3), "\n";
}
foreach ($modes as $signedOnly) {
    $userData = array('projectid' => 123, 'sign_password' => 'private') + ($signedOnly ? array('signed_only' => true) : array());
    try {
        $result = $signedOnly
            ? WebToPay::validateAndParseData($encrypted, 123, 'private', true)
            : WebToPay::validateAndParseData($encrypted, 123, 'private');
        echo $result['status'], "\n";
    } catch (WebToPayException $exception) {
        echo $exception->getCode(), "\n";
    }
    try {
        $result = WebToPay::checkResponse($encrypted, $userData);
        echo $result['status'], "\n";
    } catch (WebToPayException $exception) {
        echo $exception->getCode(), "\n";
    }
}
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
