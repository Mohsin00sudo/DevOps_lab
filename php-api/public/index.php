<?php
declare(strict_types=1);

// Front controller: every request to the PHP container lands here.
require __DIR__ . '/../src/MlClient.php';
require __DIR__ . '/../src/HistoryStore.php';
require __DIR__ . '/../src/Gateway.php';

use IdsGateway\Gateway;
use IdsGateway\HistoryStore;
use IdsGateway\HttpMlClient;

$config = [
    'ml_url' => getenv('ML_SERVICE_URL') ?: 'http://127.0.0.1:5000',
    'history_db' => getenv('HISTORY_DB') ?: sys_get_temp_dir() . '/ids-history.sqlite',
    'cors_origin' => getenv('CORS_ORIGIN') ?: '*',
];

try {
    $gateway = new Gateway(
        new HttpMlClient($config['ml_url']),
        new HistoryStore($config['history_db']),
        $config['cors_origin'],
    );
    $response = $gateway->handle(
        $_SERVER['REQUEST_METHOD'] ?? 'GET',
        $_SERVER['REQUEST_URI'] ?? '/',
        (string) file_get_contents('php://input'),
    );
} catch (Throwable $exception) {
    error_log('[php-api] ' . $exception->getMessage());
    $response = ['status' => 500, 'headers' => ['Content-Type' => 'application/json'],
                 'body' => ['error' => 'Gateway error']];
}

http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) {
    header("$name: $value");
}
if ($response['body'] !== null) {
    echo json_encode($response['body'], JSON_UNESCAPED_SLASHES);
}
