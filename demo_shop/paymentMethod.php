<?php

require_once 'includes/helpers.php';
require_once 'includes/config.php';
require_once '../src/includes.php';

$post = $_POST;
$id = isset($post['id']) ? $post['id'] : null;
if (!is_scalar($id) || !isset($shopItems[$id])) {
    redirect_to(get_address());
}
$item = $shopItems[$id];

$amount = $item['price'];
$currency = $item['currency'];

try {
    $methods = WebToPay::getPaymentMethodList($config['projectid'], $currency)
        ->filterForAmount($amount, $currency)
        ->setDefaultLanguage('en');
} catch (Exception $e) {
    log_failure('Payment methods', $e);
    http_response_code(503);
    exit(template('Could not load payment methods. Please try again later.'));
}

echo template('paymentMethod.html', array(
    'methods' => $methods,
    'post' => $post,
));
