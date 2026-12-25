<?php

require_once 'includes/helpers.php';
require_once 'includes/config.php';

try {
    $data = load_data();
} catch (Exception $e) {
    log_failure('Order list', $e);
    http_response_code(500);
    exit(template('Could not load orders. Please try again later.'));
}

echo template('orders.html', array(
    'orders' => isset($data['orders']) ? $data['orders'] : array(),
    'sms' => isset($data['sms']) ? $data['sms'] : array()
));
