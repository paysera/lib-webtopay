<?php

use PHPUnit\Framework\TestCase;

class DemoShopTest extends TestCase {
    private static $key;
    private $dir;
    private $shop;

    /** @before */
    public function createShop() {
        if (!self::$key) {
            self::$key = openssl_pkey_new(array('private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
        }
        $this->dir = sys_get_temp_dir() . '/webtopay-demo-' . bin2hex(openssl_random_pseudo_bytes(16));
        $this->shop = $this->dir . '/demo_shop';
        foreach (array('', '/src', '/demo_shop', '/demo_shop/includes', '/demo_shop/var') as $path) {
            mkdir($this->dir . $path, 0700);
        }
        foreach (array('src/includes.php', 'src/WebToPay.php', 'src/WebToPayException.php',
            'demo_shop/includes/helpers.php', 'demo_shop/includes/config.php') as $path) {
            copy(dirname(__DIR__) . '/' . $path, $this->dir . '/' . $path);
        }
        $this->configure('test-password', '123');
        symlink(dirname(__DIR__) . '/src/WebToPay', $this->dir . '/src/WebToPay');
        symlink(dirname(__DIR__) . '/demo_shop/templates', $this->shop . '/templates');
        $details = openssl_pkey_get_details(self::$key);
        $key = array('kid' => 'demo', 'alg' => 'RS256', 'public_key' => $details['key']);
        file_put_contents($this->dir . '/src/callback-signing-keys.json', json_encode(array('keys' => array($key))));
    }

    private function configure($password, $projectId) {
        $config = file_get_contents(dirname(__DIR__) . '/demo_shop/includes/config.php');
        $config = str_replace("=> 'YOUR_PROJECT_PASSWORD'", "=> '" . $password . "'", $config, $passwords);
        $config = str_replace("'projectid' => 0", "'projectid' => " . $projectId, $config, $projectIds);
        $this->assertSame(array(1, 1), array($passwords, $projectIds));
        file_put_contents($this->shop . '/includes/config.php', $config);
    }

    /** @after */
    public function removeShop() {
        $files = new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            if ($file->isLink() || $file->isFile()) {
                unlink($file->getPathname());
            } else {
                rmdir($file->getPathname());
            }
        }
        rmdir($this->dir);
    }

    private function start($page, $fields = array(), $answer = 'callback', $post = array()) {
        $query = array('answer' => $answer);
        if ($fields) {
            $util = new WebToPay_Util();
            $query['data'] = $util->encodeSafeUrlBase64(http_build_query($fields + array('projectid' => 123)));
            openssl_sign($query['data'], $signature, self::$key, OPENSSL_ALGO_SHA256);
            $query['ss4'] = $util->encodeSafeUrlBase64($signature);
            $query['ss4_kid'] = 'demo';
        }
        $script = '$_SERVER["HTTP_HOST"]="shop.example"; parse_str($argv[3], $_POST); '
            . '$_GET=json_decode($argv[1],true); require $argv[2];';
        $command = escapeshellarg(PHP_BINARY) . ' -d log_errors=1 -d error_log=errors.log -r '
            . escapeshellarg($script) . ' ' . escapeshellarg(json_encode($query)) . ' '
            . escapeshellarg(dirname(__DIR__) . '/demo_shop/' . $page . '.php') . ' '
            . escapeshellarg(http_build_query($post + array('id' => 0)));
        $process = proc_open($command, array(1 => array('pipe', 'w')), $pipes, $this->shop);
        return array($process, $pipes[1]);
    }

    private function finish($request) {
        list($process, $stdout) = $request;
        $output = stream_get_contents($stdout);
        fclose($stdout);
        $this->assertSame(0, proc_close($process), $this->log());
        return $output;
    }

    private function log() {
        $path = $this->shop . '/errors.log';
        return is_file($path) ? file_get_contents($path) : '';
    }

    private function payment($status) {
        return array('status' => $status, 'orderid' => '1', 'amount' => '100', 'currency' => 'EUR', 'test' => '1');
    }

    private function refund($amount) {
        return $this->payment('5') + array(
            'requestid' => '4321', 'refund_timestamp' => '1730000000',
            'refund_amount' => $amount, 'refund_currency' => 'EUR',
        );
    }

    public function testDemoStopsUntilItIsConfigured() {
        foreach (array(array('YOUR_PROJECT_PASSWORD', '123'), array('', '123'), array('test-password', '0')) as $values) {
            $this->configure($values[0], $values[1]);
            foreach (array('index', 'buy', 'orders', 'paymentMethod', 'request', 'response', 'sms') as $page) {
                $output = $this->finish($this->start($page, $this->payment('1')));
                $this->assertNotFalse(strpos($output, 'Set your project ID and password'), $page);
            }
        }
        $this->assertFalse(is_file($this->shop . '/var/data.php'));
    }

    public function testConcurrentWritersAndRepeatedRefunds() {
        $this->finish($this->start('request'));
        $this->assertSame('OK', $this->finish($this->start('response', $this->payment('1'))));
        $lock = fopen($this->shop . '/var/data.lock', 'c');
        flock($lock, LOCK_EX);
        $requests = array(
            $this->start('response', $this->refund('0.20')),
            $this->start('response', $this->refund('0.30')),
            $this->start('response', $this->payment('1')),
            $this->start('response', $this->payment('3')),
            $this->start('sms', array('type' => 'micro', 'id' => '12345', 'sms' => 'private text')),
            $this->start('sms', array('type' => 'micro', 'id' => '12345', 'sms' => 'private text')),
        );
        $newOrder = $this->start('request');
        flock($lock, LOCK_UN);
        fclose($lock);
        foreach ($requests as $request) {
            $this->assertSame('OK', $this->finish($request), $this->log());
        }
        $this->finish($newOrder);
        $this->assertSame('OK', $this->finish($this->start('response', $this->refund('0.20'))));
        $this->assertNotFalse(strpos($this->log(), 'Reconcile order 1'));
        $orders = $this->finish($this->start('orders'));
        foreach (array('0.20 EUR', '0.30 EUR', 'done', 'Additional server response', 'id: 12345', 'new') as $value) {
            $this->assertSame(1, substr_count($orders, $value), $value);
        }
        $stored = file_get_contents($this->shop . '/var/data.php');
        foreach (array('private text', 'ss4', '_GET') as $private) {
            $this->assertFalse(strpos($stored . $orders . $this->log(), $private));
        }
    }

    public function testOnlyMatchingPaymentCallbackConfirmsOrder() {
        $this->finish($this->start('request'));
        $file = $this->shop . '/var/data.php';
        $before = file_get_contents($file);
        foreach (array('0', '2') as $status) {
            $this->assertSame('OK', $this->finish($this->start('response', $this->payment($status))));
        }
        $report = $this->payment('4') + array('requestid' => '98765');
        $this->assertSame('OK', $this->finish($this->start('response', $report)));
        $this->assertNotFalse(strpos($this->log(), 'requestid=98765'));
        foreach (array('1', '5') as $status) {
            $fields = $status === '1' ? $this->payment('1') : $this->refund('0.25');
            foreach (array('amount' => '25', 'currency' => 'USD', 'test' => '0', 'orderid' => '2') as $key => $value) {
                $this->assertSame('FAIL', $this->finish($this->start('response', array($key => $value) + $fields)));
            }
        }
        foreach (array($this->payment('1'), $this->payment('2'), array()) as $fields) {
            $return = $this->finish($this->start('response', $fields, 'accept'));
            $this->assertNotFalse(strpos($return, 'Check your payment status'));
        }
        $this->assertFalse(strpos($this->log(), 'Payment return failed'));
        $this->assertNotFalse(strpos($this->log(), 'Unexpected test mode, order amount or currency'));
        $this->assertNotFalse(strpos($this->log(), 'orderid=1'));
        $this->assertNotFalse(strpos($this->log(), 'Payment report'));
        $this->assertSame('FAIL', $this->finish($this->start('sms')));
        $this->assertNotFalse(strpos($this->log(), 'SMS callback failed'));
        $this->assertSame($before, file_get_contents($file));
    }

    public function testSavedListFailureLogsTheCauseOnlyInThePrivateLog() {
        file_put_contents($this->dir . '/src/callback-signing-keys.json', '{"keys":[]}');
        $this->assertSame('FAIL', $this->finish($this->start('response', $this->payment('1'))));
        $this->assertNotFalse(strpos($this->log(), 'No usable key in the callback signing key list'));
        $this->assertFalse(strpos($this->log(), 'callback-signing-keys.json'));
    }

    public function testStorageFailureDoesNotAcknowledgeCallbacksOrReplaceOrders() {
        $this->finish($this->start('request'));
        $file = $this->shop . '/var/data.php';
        $before = file_get_contents($file);
        unlink($this->shop . '/var/data.lock');
        mkdir($this->shop . '/var/data.lock');
        $this->assertSame('FAIL', $this->finish($this->start('response', $this->payment('1'))));
        $this->assertSame('FAIL', $this->finish($this->start('response', $this->refund('0.50'))));
        $this->assertSame('FAIL', $this->finish($this->start('sms', array('type' => 'micro', 'id' => '123'))));
        $this->assertNotFalse(strpos($this->finish($this->start('orders')), 'Could not load orders'));
        $this->assertNotFalse(strpos($this->finish($this->start('request')), 'Could not create the order'));
        $this->assertSame($before, file_get_contents($file));
    }

    public function testInvalidOrderIsNeverSaved() {
        $post = array('p_countrycode' => 'private value');
        $page = $this->finish($this->start('request', array(), 'callback', $post));
        $this->assertNotFalse(strpos($page, 'Check your order details'));
        $this->assertFalse(strpos($this->log() . $page, 'private value'));
        $this->assertFalse(is_file($this->shop . '/var/data.php'));
    }

    public function testPaymentMethodPageHandlesConfigurationFailure() {
        file_put_contents($this->shop . '/includes/config.php', "\n\$config['projectid'] = null;\n", FILE_APPEND);
        $page = $this->finish($this->start('paymentMethod'));
        $this->assertNotFalse(strpos($page, 'Could not load payment methods'));
        $this->assertFalse(strpos($page, 'project ID'));
        $this->assertNotFalse(strpos($this->log(), 'You have to provide project ID'));
    }

    public function testInvalidBytesInUnneededFieldsDoNotBlockStorage() {
        $post = array('p_firstname' => "private\xff", 'payment' => 'card');
        $this->finish($this->start('request', array(), 'callback', $post));
        foreach (array('3', '1') as $status) {
            $fields = $this->payment($status) + array('p_email' => "private\xff");
            $this->assertSame('OK', $this->finish($this->start('response', $fields)));
        }
        $stored = file_get_contents($this->shop . '/var/data.php');
        $orders = $this->finish($this->start('orders'));
        $this->assertNotFalse(strpos($orders, 'done'));
        $this->assertNotFalse(strpos($orders, 'card'));
        $this->assertFalse(strpos($stored . $orders . $this->log(), 'private'));
    }

    public function testRepeatedPaymentConfirmationAfterAFullRefundStaysUnderReview() {
        $this->finish($this->start('request'));
        $this->assertSame('OK', $this->finish($this->start('response', $this->refund('1.00'))));
        $this->assertSame('OK', $this->finish($this->start('response', $this->payment('1'))));
        $this->assertSame('OK', $this->finish($this->start('response', $this->payment('1'))));
        $this->assertSame(1, substr_count($this->log(), 'Reconcile order 1'));
        $orders = $this->finish($this->start('orders'));
        $this->assertNotFalse(strpos($orders, 'Needs review'));
        $this->assertFalse(strpos($orders, 'done'));
    }

    public function testLegacyOrderSurvivesARefundBeforeConfirmation() {
        $order = array(
            'item' => array('price' => 100, 'currency' => 'EUR', 'title' => "Legacy item\xff"),
            'additionalData' => array('p_firstname' => "private\xff"), 'status' => 'new',
        );
        $legacy = array(
            'orderid' => 1, 'orders' => array(1 => $order),
            'sms' => array(array('_GET' => array('data' => "private\xff"), 'parsedData' => array('id' => '321'))),
        );
        $file = $this->shop . '/var/data.php';
        file_put_contents($file, '<?php return ' . var_export($legacy, true) . ';');
        $this->assertSame('OK', $this->finish($this->start('response', $this->refund('0.40'))));
        $this->assertFalse(strpos($this->finish($this->start('orders')), 'done'));
        $this->assertSame('OK', $this->finish($this->start('response', $this->payment('1'))));
        $this->assertSame('OK', $this->finish($this->start('response', $this->payment('1'))));
        $this->assertSame('OK', $this->finish($this->start('sms', array('type' => 'micro', 'id' => '321'))));
        $orders = $this->finish($this->start('orders'));
        $this->assertFalse(strpos($orders, 'done'));
        $this->assertSame(1, substr_count($orders, 'id: 321'));
        $this->assertNotFalse(strpos($this->log(), 'Reconcile order 1'));
        $this->assertFalse(strpos(file_get_contents($file), '_GET'));
        $this->assertFalse(strpos(file_get_contents($file), 'private'));
        foreach (array('Legacy item', 'Needs review', '0.40 EUR', 'status: 1') as $value) {
            $this->assertNotFalse(strpos($orders, $value));
        }
    }
}
