<?php

require_once 'includes/helpers.php';
require_once 'includes/config.php';
require_once '../src/includes.php';

$get = $_GET;
$answer = isset($get['answer']) ? $get['answer'] : 'cancel';

if ('callback' == $answer) {
    try {
        $response = WebToPay::validateAndParseData($get, $config['projectid'], $config['sign_password']);
        $orderId = isset($response['orderid']) ? $response['orderid'] : null;

        $data = load_data();
        if (!is_string($orderId) || $orderId === '' || !isset($data['orders'][$orderId])) {
            throw new Exception('Order with this ID not found');
        }
        $order = $data['orders'][$orderId];

        if (!isset($response['status'])) {
            throw new Exception('Missing callback status');
        }
        if ($response['status'] === '1' || $response['status'] === '5') {
            if (
                !isset($response['test'], $response['amount'], $response['currency'])
                || $response['test'] !== (string) $config['test']
                || $response['amount'] !== (string) $order['item']['price']
                || $response['currency'] !== $order['item']['currency']
            ) {
                throw new Exception('Unexpected test mode, order amount or currency');
            }
            if ($response['status'] === '5') {
                $refund = array();
                foreach (array('requestid', 'refund_timestamp', 'refund_amount', 'refund_currency') as $field) {
                    if (!isset($response[$field]) || !is_string($response[$field]) || $response[$field] === '') {
                        throw new Exception('Missing refund details');
                    }
                    $refund[$field] = $response[$field];
                }
                if (!isset($order['refunds']) || !in_array($refund, $order['refunds'], true)) {
                    $order['refunds'][] = $refund;
                }
                $order['status'] = 'refund reported';
            } elseif (!isset($order['response'])) {
                $order['response'] = $response;
                $order['status'] = isset($order['refunds']) ? 'refund reported' : 'done';
            }
            $data['orders'][$orderId] = $order;
            save_data($data);
            echo 'OK';
        } elseif ($response['status'] === '3') {
            $data['orders'][$orderId]['additionalResponse'] = $response;
            save_data($data);
        }
    } catch (Exception $e) {
        error_log($e->getMessage());
        echo 'FAIL';
    }
} else if ('accept' == $answer) {
    try {
        $response = WebToPay::validateAndParseData($get, $config['projectid'], $config['sign_password']);
        if ($response['status'] == 1 || $response['status'] == 2) {
            // You can start providing services when you get confirmation with accept url
            // Be sure to check if this order is not yet confirmed - user can refresh page anytime
            // status 2 means that payment has been got but it's not yet confirmed
            // @todo: get order by $response['orderid'], validate test (!), amount and currency
            echo 'Your payment has been got successfuly, it will be confirmed shortly<br />';
        }
    } catch (Exception $e) {
        echo 'Your payment is not yet confirmed, system error<br />';
    }
    echo template('Thank you for buying<br /><a href="' . get_address('orders.php') . '">Orders</a>');
} else {
    echo template('<div class="error">Payment rejected.</div>');
}

