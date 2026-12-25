<?php

require_once 'includes/helpers.php';
require_once 'includes/config.php';
require_once '../src/includes.php';

$post = $_POST;
$id = $post['id'];
if (!isset($shopItems[$id])) {
    redirect_to(get_address());
}
$item = $shopItems[$id];

try {
    $orderid = update_data(function (&$data) use ($item, $post, $config) {
        $id = isset($data['orderid']) ? $data['orderid'] + 1 : 1;
        $data['orderid'] = $id;
        $data['orders'][$id] = array(
            'item' => $item,
            'test' => (string) $config['test'],
            'status' => 'new',
            'additionalData' => $post,
        );
        return $id;
    });
} catch (Exception $e) {
    log_failure('Order creation', $e);
    http_response_code(500);
    exit('FAIL');
}

$order = array(
    'amount' => $item['price'],
    'currency' => $item['currency'],
    'orderid' => $orderid,
);

WebToPay::redirectToPayment(array_merge(
    $post,
    $config,
    $order
));
