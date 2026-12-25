<?php

ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Europe/Vilnius');

session_start();

function template($filename, $vars = null) {
    if ($vars === null) {
        $content = $filename;
    } else {
        extract($vars, EXTR_SKIP);
        ob_start();
        include 'templates/' . $filename . '.php';
        $content = ob_get_clean();
    }

    ob_start();
    include 'templates/base.html.php';
    return ob_get_clean();
}

function h($var) {
    return is_scalar($var) ? htmlspecialchars($var, ENT_QUOTES, 'UTF-8') : '';
}

function get_address($scriptName = '') {
    $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] == 'on' ? 'https' : 'http';
    return $protocol.'://' . $_SERVER['HTTP_HOST'] . dirname($_SERVER['SCRIPT_NAME']) . '/' . $scriptName;
}

function redirect_to($url) {
    header('Location: '.$url);
    exit;
}

function log_failure($operation, Exception $error) {
    $message = $operation . ' failed: ' . get_class($error) . ' (' . $error->getCode() . ')';
    if ($error->getPrevious() !== null && ($error instanceof WebToPay_Exception_Configuration
        || ($error instanceof WebToPayException && $error->getCode() === WebToPayException::E_SERVICE))
    ) {
        $message .= ' ' . str_replace(array("\r", "\n"), ' ', $error->getPrevious()->getMessage());
    }
    error_log($message);
}

function sms_details(array $message) {
    $details = array();
    foreach (array('id', 'smsid', 'amount', 'currency', 'test', 'status') as $field) {
        if (isset($message[$field]) && is_string($message[$field])) {
            $details[$field] = $message[$field];
        }
    }
    return $details;
}

function lock_orders($mode) {
    $lock = fopen(__DIR__ . '/../var/data.lock', 'c');
    if (!$lock || !flock($lock, $mode)) {
        throw new RuntimeException('Cannot lock the order file');
    }
    return $lock;
}

function update_data(Closure $change) {
    $lock = lock_orders(LOCK_EX);
    try {
        $data = read_order_file();
        $result = $change($data);
        save_data($data);
    } catch (Exception $e) {
        fclose($lock);
        throw $e;
    }
    fclose($lock);
    return $result;
}

function save_data(array $data) {
    $json = json_encode($data);
    if ($json === false || json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException('Cannot encode the order data');
    }
    $contents = "<?php exit; ?>\n" . $json;
    $file = __DIR__ . '/../var/data.php';
    $temporary = $file . '.' . uniqid('', true) . '.php';
    $fp = fopen($temporary, 'xb');
    if (!$fp) {
        throw new RuntimeException('Cannot create a temporary order file');
    }
    $written = fwrite($fp, $contents) === strlen($contents) && fflush($fp);
    if (!fclose($fp) || !$written || !rename($temporary, $file)) {
        unlink($temporary);
        throw new RuntimeException('Cannot save the order data');
    }
}

function load_data() {
    $lock = lock_orders(LOCK_SH);
    $data = read_order_file();
    fclose($lock);
    return $data;
}

function read_order_file() {
    $file = __DIR__ . '/../var/data.php';
    clearstatcache(true, $file);
    if (!file_exists($file)) {
        return array();
    }
    $contents = file_get_contents($file);
    $prefix = "<?php exit; ?>\n";
    if (strpos($contents, $prefix) === 0) {
        $data = json_decode(substr($contents, strlen($prefix)), true);
    } elseif (strpos($contents, '<?php return ') === 0) {
        $data = include $file;
    }
    if (!isset($data) || !is_array($data)) {
        throw new RuntimeException('Cannot read the order data');
    }
    return $data;
}
