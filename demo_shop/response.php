<?php

require_once 'includes/helpers.php';
require_once 'includes/config.php';
require_once '../src/includes.php';

function record_refund(&$order, $response) {
    $refund = array();
    foreach (array('requestid', 'refund_timestamp', 'refund_amount', 'refund_currency') as $field) {
        if (!isset($response[$field]) || !is_string($response[$field]) || $response[$field] === '') {
            throw new Exception('Missing refund details');
        }
        $refund[$field] = $response[$field];
    }
    if (isset($order['refunds']) && in_array($refund, $order['refunds'], true)) {
        error_log('Identical refund skipped. Reconcile order ' . (int) $response['orderid'] . ' with Paysera.');
        return;
    }
    $order['refunds'][] = $refund;
}

function record_callback(array $response, $test) {
    if ($response['type'] !== 'macro' || !isset($response['status'])) {
        throw new Exception('Expected a payment callback');
    }
    if (in_array($response['status'], array('0', '2'), true)) {
        return;
    }
    if ($response['status'] === '4') {
        $ids = array_intersect_key($response, array('projectid' => true, 'orderid' => true, 'requestid' => true));
        error_log('Payment report for reconciliation: ' . http_build_query(array_filter($ids, 'is_string'), '', '&'));
        return;
    }
    update_data(function (&$data) use ($response, $test) {
        $orderId = isset($response['orderid']) ? $response['orderid'] : null;
        if (!is_string($orderId) || $orderId === '' || !isset($data['orders'][$orderId])) {
            throw new Exception('Order with this ID not found');
        }
        $order = &$data['orders'][$orderId];
        if ($response['status'] === '3') {
            $order['additionalResponse'] = payment_details($response);
            return;
        }
        $orderTest = isset($order['test']) ? $order['test'] : (string) $test;
        if (
            !isset($response['test'], $response['amount'], $response['currency'])
            || $response['test'] !== $orderTest
            || $response['amount'] !== (string) $order['item']['price']
            || $response['currency'] !== $order['item']['currency']
        ) {
            throw new Exception('Unexpected test mode, order amount or currency');
        }
        if ($response['status'] === WebToPay::STATUS_REFUND) {
            record_refund($order, $response);
        } elseif ($response['status'] === WebToPay::STATUS_PAYMENT_CONFIRMED) {
            if (isset($order['response'])) {
                return;
            }
            $order['response'] = payment_details($response);
            if (!empty($order['refunds'])) {
                $order['status'] = 'Needs review';
                error_log('Payment confirmed after refund. Reconcile order ' . (int) $orderId . ' with Paysera.');
                return;
            }
            $order['status'] = 'done';
        } else {
            throw new Exception('Unexpected callback status');
        }
    });
}

$answer = isset($_GET['answer']) ? $_GET['answer'] : 'cancel';
if ($answer === 'callback') {
    try {
        $response = WebToPay::validateAndParseData($_GET, $config['projectid'], $config['sign_password']);
        record_callback($response, $config['test']);
        echo 'OK';
    } catch (Exception $e) {
        log_failure('Payment callback', $e, isset($response['orderid']) ? $response['orderid'] : null);
        echo 'FAIL';
    }
} elseif ($answer === 'accept') {
    echo template('Check your payment status on the <a href="orders.php">Orders</a> page.');
} else {
    echo template('<div class="error">Payment rejected.</div>');
}
