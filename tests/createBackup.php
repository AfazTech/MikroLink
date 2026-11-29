<?php
require __DIR__ . '/../vendor/autoload.php';

use MikrotikApi\MikroLink;

$host = getenv('ROUTEROS_HOST');
$user = getenv('ROUTEROS_USER');
$password = getenv('ROUTEROS_PASSWORD');
if (!$host || !$user || $password === false || $password === '') {
    throw new RuntimeException('Set ROUTEROS_HOST, ROUTEROS_USER and ROUTEROS_PASSWORD.');
}
$api = new MikroLink(10);
try {
    if (!$api->connect($host, $user, $password, 8729, true)) {
        throw new RuntimeException('Connection failed.');
    }
    $result = $api->exec('/system/backup/save', ['name' => 'mikrolink-backup']);
    if (is_array($result) && (isset($result['!trap']) || isset($result['!fatal']))) {
        throw new RuntimeException('Backup failed.');
    }
    print_r($result);
} finally {
    $api->disconnect();
}
