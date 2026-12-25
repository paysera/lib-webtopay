<?php

declare(strict_types=1);

$bundle = file_get_contents(__DIR__ . '/WebToPay.php');
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/src'));
foreach ($files as $file) {
    if ($file->getExtension() !== 'php' || $file->getFilename() === 'includes.php') {
        continue;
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
