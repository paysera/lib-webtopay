<?php

require_once 'includes/helpers.php';
require_once 'includes/config.php';
require_once '../src/includes.php';

try {
    $message = WebToPay::validateAndParseData($_GET, $config['projectid'], $config['sign_password']);
    if ($message['type'] !== 'micro') {
        throw new Exception('Expected an SMS callback');
    }
    if (!isset($message['id']) || !is_string($message['id']) || $message['id'] === '') {
        throw new Exception('Missing SMS ID');
    }
    update_data(function (&$data) use ($message) {
        if (isset($data['sms'])) {
            foreach ($data['sms'] as $entry) {
                if (isset($entry['parsedData']['id']) && $entry['parsedData']['id'] === $message['id']) {
                    return;
                }
            }
        }
        $data['sms'][] = array('parsedData' => sms_details($message));
    });
    echo 'OK';
} catch (Exception $e) {
    log_failure('SMS callback', $e);
    echo 'FAIL';
}
