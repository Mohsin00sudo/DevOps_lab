<?php
declare(strict_types=1);

namespace IdsGateway;

/**
 * PHP API gateway in front of the Python ML service.
 *
 *   Angular  ->  PHP gateway (this class)  ->  Flask ML service (model)
 *
 * The gateway owns everything that is not machine learning: routing, CORS,
 * request limits, request ids, error mapping and the prediction history.
 * handle() is a pure function of its inputs, so it is unit tested without a
 * web server (tests/run_tests.php).
 */
final class Gateway
{
    public const VERSION = '1.0.0';
    public const MAX_BODY_BYTES = 65536;
    public const MAX_FIELDS = 100;

    public function __construct(
        private readonly MlClientInterface $ml,
        private readonly HistoryStore $history,
        private readonly string $corsOrigin = '*',
    ) {
    }

    /**
     * @return array{status:int, headers:array<string,string>, body:array|null}
     */
    public function handle(string $method, string $uri, string $rawBody = ''): array
    {
        $requestId = bin2hex(random_bytes(8));
        $path = rtrim((string) parse_url($uri, PHP_URL_PATH), '/') ?: '/';
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        $method = strtoupper($method);

        if ($method === 'OPTIONS') {
            return $this->respond(204, null, $requestId);   // CORS preflight
        }

        $routes = [
            '/api/health' => ['GET' => fn() => $this->health($requestId)],
            '/api/predict' => ['POST' => fn() => $this->predict($rawBody, $requestId)],
            '/api/history' => ['GET' => fn() => $this->historyList($query, $requestId)],
            '/api' => ['GET' => fn() => $this->index($requestId)],
        ];

        if (!isset($routes[$path])) {
            return $this->error(404, 'Not found', $requestId, ['path' => $path]);
        }
        if (!isset($routes[$path][$method])) {
            $allowed = implode(', ', array_keys($routes[$path]));
            $response = $this->error(405, 'Method not allowed', $requestId, ['allowed' => $allowed]);
            $response['headers']['Allow'] = $allowed;
            return $response;
        }
        return $routes[$path][$method]();
    }

    private function index(string $requestId): array
    {
        return $this->respond(200, [
            'service' => 'php-api-gateway',
            'version' => self::VERSION,
            'endpoints' => ['GET /api/health', 'POST /api/predict', 'GET /api/history?limit=20'],
        ], $requestId);
    }

    private function health(string $requestId): array
    {
        $body = [
            'status' => 'ok',
            'gateway' => ['service' => 'php-api-gateway', 'version' => self::VERSION,
                          'php' => PHP_VERSION, 'predictions_logged' => $this->history->count()],
        ];
        try {
            [$status, $ml] = $this->ml->get('/health');
            $body['ml_service'] = $ml;
            if ($status !== 200) {
                $body['status'] = 'degraded';
            }
        } catch (MlUnavailable $exception) {
            $body['status'] = 'degraded';
            $body['ml_service'] = ['status' => 'unreachable'];
        }
        return $this->respond($body['status'] === 'ok' ? 200 : 503, $body, $requestId);
    }

    private function predict(string $rawBody, string $requestId): array
    {
        $problem = self::validateBody($rawBody);
        if ($problem !== null) {
            return $this->error(400, $problem, $requestId);
        }
        $payload = json_decode($rawBody, true);

        $started = microtime(true);
        try {
            [$status, $result] = $this->ml->postJson('/predict', $payload);
        } catch (MlUnavailable $exception) {
            return $this->error(502, 'ML service unavailable', $requestId);
        }
        $latencyMs = (microtime(true) - $started) * 1000;

        if ($status === 200) {
            $this->history->add($requestId, $result, $latencyMs);
            $result['gateway'] = ['service' => 'php-api-gateway', 'request_id' => $requestId,
                                  'latency_ms' => round($latencyMs, 1)];
        }
        // 400 answers from the ML service (schema errors) are passed through unchanged.
        return $this->respond($status, $result, $requestId);
    }

    private function historyList(array $query, string $requestId): array
    {
        $limit = self::parseLimit($query['limit'] ?? null);
        $items = $this->history->recent($limit);
        return $this->respond(200, ['count' => count($items), 'limit' => $limit, 'items' => $items], $requestId);
    }

    /** First line of defence before the ML service sees the request. Null = valid. */
    public static function validateBody(string $rawBody): ?string
    {
        if ($rawBody === '') {
            return 'Request body is empty';
        }
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return 'Request body is larger than 64 KB';
        }
        $data = json_decode($rawBody, true);
        if (!is_array($data) || $data === [] || array_is_list($data)) {
            return 'Expected a non-empty JSON object';
        }
        if (count($data) > self::MAX_FIELDS) {
            return 'Too many fields';
        }
        return null;
    }

    public static function parseLimit(mixed $value): int
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return 20;
        }
        return max(1, min(100, (int) $value));
    }

    private function error(int $status, string $message, string $requestId, array $extra = []): array
    {
        return $this->respond($status, ['error' => $message] + $extra, $requestId);
    }

    private function respond(int $status, ?array $body, string $requestId): array
    {
        return [
            'status' => $status,
            'headers' => [
                'Content-Type' => 'application/json',
                'Access-Control-Allow-Origin' => $this->corsOrigin,
                'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
                'Access-Control-Allow-Headers' => 'Content-Type',
                'Access-Control-Max-Age' => '600',
                'X-Request-Id' => $requestId,
            ],
            'body' => $body,
        ];
    }
}
