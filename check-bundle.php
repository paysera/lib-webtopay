<?php

declare(strict_types=1);

require __DIR__ . '/src/includes.php';
new WebToPay_Factory();

$bundle = file_get_contents(__DIR__ . '/WebToPay.php');
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/src'));
foreach ($files as $file) {
    if ($file->getExtension() !== 'php' || $file->getFilename() === 'includes.php') {
        continue;
    }

    if (!in_array($file->getRealPath(), get_included_files(), true)) {
        throw new RuntimeException('Missing from src/includes.php: ' . $file->getFilename());
    }

    $source = file_get_contents($file->getPathname());
    $body = trim(preg_replace('/^<\?php\s*(declare\(strict_types=1\);)?/', '', $source));
    $bundle = str_replace($body, '', $bundle, $count);
    if ($count !== 1) {
        throw new RuntimeException('Rebuild WebToPay.php to include exactly one copy of ' . $file->getFilename());
    }
}

$header = preg_replace('~^<\?php\s*/\*.*?\*/\s*~s', '', $bundle);
if (trim($header) !== 'declare(strict_types=1);') {
    throw new RuntimeException('Unexpected code in WebToPay.php. Rebuild the file.');
}
