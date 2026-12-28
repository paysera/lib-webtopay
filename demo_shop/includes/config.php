<?php
$config = array(
    'sign_password' => 'YOUR_PROJECT_PASSWORD',
    'projectid' => 0,

    'test' => 1,            // disable in production
    'accepturl' => get_address('response.php?answer=accept'),
    'cancelurl' => get_address('response.php?answer=cancel'),
    'callbackurl' => get_address('response.php?answer=callback'),
);

$shopItems = array(            // just sample shop items; unrelated to WebToPay library
    array(
        'title' => 'Item A',
        'price' => 100,
        'currency' => 'EUR',
    ),
    array(
        'title' => 'Item B',
        'price' => 2000,
        'currency' => 'EUR',
    ),
    array(
        'title' => 'Item C',
        'price' => 4990,
        'currency' => 'EUR',
    ),
);

if (in_array($config['sign_password'], array('', 'YOUR_PROJECT_PASSWORD'), true) || !$config['projectid']) {
    http_response_code(500);
    exit(template('Set your project ID and password in demo_shop/includes/config.php.'));
}
