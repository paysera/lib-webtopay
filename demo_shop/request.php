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

try {
    foreach ($post as $value) {
        if (!is_scalar($value)) {
            throw new WebToPay_Exception_Validation('Invalid order field');
        }
    }
    $factory = new WebToPay_Factory(array('projectId' => $config['projectid'], 'password' => $config['sign_password']));
    unset($config['projectid'], $config['sign_password'], $post['sign_password']);
    $builder = $factory->getRequestBuilder();
    $paymentUrl = update_data(function (&$data) use ($item, $post, $config, $builder) {
        $id = isset($data['orderid']) ? $data['orderid'] + 1 : 1;
        $url = $builder->buildRequestUrlFromData(array_merge($post, $config, array(
            'amount' => $item['price'],
            'currency' => $item['currency'],
            'orderid' => $id,
        )));
        $data['orderid'] = $id;
        $data['orders'][$id] = array(
            'item' => $item,
            'test' => (string) $config['test'],
            'status' => 'new',
            'additionalData' => order_parameters($post),
        );
        return $url;
    });
} catch (WebToPay_Exception_Validation $e) {
    log_failure('Order validation', $e);
    http_response_code(400);
    exit(template('Check your order details and try again.'));
} catch (Exception $e) {
    log_failure('Order creation', $e);
    http_response_code(500);
    exit(template('Could not create the order. Please try again later.'));
}

redirect_to($paymentUrl);
