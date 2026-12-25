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
        symlink(dirname(__DIR__) . '/src/WebToPay', $this->dir . '/src/WebToPay');
        symlink(dirname(__DIR__) . '/demo_shop/templates', $this->shop . '/templates');
        $details = openssl_pkey_get_details(self::$key);
        $key = array('kid' => 'demo', 'alg' => 'RS256', 'public_key' => $details['key']);
        file_put_contents($this->dir . '/src/callback-signing-keys.json', json_encode(array('keys' => array($key))));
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

    private function start($page, $fields = array(), $answer = 'callback') {
        $query = array('answer' => $answer);
        if ($fields) {
            $util = new WebToPay_Util();
            $query['data'] = $util->encodeSafeUrlBase64(http_build_query($fields + array('projectid' => 6028)));
            openssl_sign($query['data'], $signature, self::$key, OPENSSL_ALGO_SHA256);
            $query['ss4'] = $util->encodeSafeUrlBase64($signature);
            $query['ss4_kid'] = 'demo';
        }
        $script = '$_SERVER["HTTP_HOST"]="shop.example"; $_POST=array("id"=>0); '
            . '$_GET=json_decode($argv[1],true); require $argv[2];';
        $command = escapeshellarg(PHP_BINARY) . ' -d log_errors=1 -d error_log=errors.log -r '
            . escapeshellarg($script) . ' ' . escapeshellarg(json_encode($query)) . ' '
            . escapeshellarg(dirname(__DIR__) . '/demo_shop/' . $page . '.php');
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

    public function testConcurrentWritersAndRepeatedRefunds() {
        $this->finish($this->start('request'));
        $lock = fopen($this->shop . '/var/data.lock', 'c');
        flock($lock, LOCK_EX);
        $requests = array(
            $this->start('response', $this->refund('0.20')),
            $this->start('response', $this->refund('0.30')),
            $this->start('response', $this->payment('1')),
            $this->start('response', $this->payment('3')),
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
        foreach (array('0', '2', '4') as $status) {
            $this->assertSame('OK', $this->finish($this->start('response', $this->payment($status))));
        }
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
        $this->assertNotFalse(strpos($this->log(), 'Payment return failed'));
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
        $this->assertSame($before, file_get_contents($file));
    }

    public function testLegacyOrderSurvivesARefundBeforeConfirmation() {
        $order = array(
            'item' => array('price' => 100, 'currency' => 'EUR', 'title' => 'Legacy item'),
            'additionalData' => array(), 'status' => 'new',
        );
        $legacy = array('orderid' => 1, 'orders' => array(1 => $order));
        $file = $this->shop . '/var/data.php';
        file_put_contents($file, '<?php return ' . var_export($legacy, true) . ';');
        $this->assertSame('OK', $this->finish($this->start('response', $this->refund('0.40'))));
        $this->assertFalse(strpos($this->finish($this->start('orders')), 'done'));
        $this->assertSame('OK', $this->finish($this->start('response', $this->payment('1'))));
        $orders = $this->finish($this->start('orders'));
        foreach (array('Legacy item', 'done', '0.40 EUR') as $value) {
            $this->assertNotFalse(strpos($orders, $value));
        }
    }
}
