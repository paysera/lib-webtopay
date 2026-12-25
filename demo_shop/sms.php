<?php

require_once 'includes/helpers.php';
require_once 'includes/config.php';
require_once '../src/includes.php';

try {
    $message = WebToPay::validateAndParseData($_GET, $config['projectid'], $config['sign_password']);
    if ($message['type'] !== 'micro') {
        throw new Exception('Expected an SMS callback');
    }
    update_data(function (&$data) use ($message) {
        $data['sms'][] = array('parsedData' => sms_details($message));
    });
    echo 'OK';
} catch (Exception $e) {
    log_failure('SMS callback', $e);
    echo 'FAIL';
}
