<?php
declare(strict_types=1);

// Dependency-free unit tests for the PHP gateway:  php php-api/tests/run_tests.php
// A fake ML client replaces the Flask service, so no server or network is needed.

require __DIR__ . '/../src/MlClient.php';
require __DIR__ . '/../src/HistoryStore.php';
require __DIR__ . '/../src/Gateway.php';

use IdsGateway\Gateway;
use IdsGateway\HistoryStore;
use IdsGateway\MlClientInterface;
use IdsGateway\MlUnavailable;

final class FakeMl implements MlClientInterface
{
    public array $calls = [];

    public function __construct(private bool $up = true, private int $predictStatus = 200)
    {
    }

    public function get(string $path): array
    {
        $this->calls[] = "GET $path";
        if (!$this->up) {
            throw new MlUnavailable('down');
        }
        return [200, ['status' => 'ok', 'model_version' => '2.0']];
    }

    public function postJson(string $path, array $payload): array
    {
        $this->calls[] = "POST $path";
        if (!$this->up) {
            throw new MlUnavailable('down');
        }
        if ($this->predictStatus !== 200) {
            return [$this->predictStatus, ['error' => 'Input schema mismatch', 'missing' => ['duration']]];
        }
        return [200, [
            'prediction' => 'attack', 'classes' => ['attack', 'normal'],
            'probabilities' => [0.986881, 0.013119], 'model_version' => '2.0',
            'novelty' => ['anomaly_score' => 9.18, 'threshold' => 7.006, 'flagged' => true],
        ]];
    }
}

$failures = 0;
$count = 0;
function check(string $name, bool $condition): void
{
    global $failures, $count;
    $count++;
    if ($condition) {
        echo "  PASS  $name\n";
    } else {
        $failures++;
        echo "  FAIL  $name\n";
    }
}

function gateway(?FakeMl $ml = null): array
{
    $ml ??= new FakeMl();
    return [new Gateway($ml, new HistoryStore(':memory:'), 'http://localhost:4200'), $ml];
}

$valid = json_encode(['duration' => 0, 'protocol_type' => 'tcp']);

echo "PHP API gateway tests\n";

[$g] = gateway();
$r = $g->handle('GET', '/api/health');
check('health returns 200 when the ML service is up', $r['status'] === 200 && $r['body']['status'] === 'ok');
check('health reports the ML model version', ($r['body']['ml_service']['model_version'] ?? null) === '2.0');

[$g] = gateway(new FakeMl(false));
$r = $g->handle('GET', '/api/health');
check('health returns 503 when the ML service is down', $r['status'] === 503 && $r['body']['status'] === 'degraded');

[$g, $ml] = gateway();
$r = $g->handle('POST', '/api/predict', $valid);
check('predict forwards to the ML service', $ml->calls === ['POST /predict']);
check('predict returns the ML prediction', $r['status'] === 200 && $r['body']['prediction'] === 'attack');
check('predict adds gateway metadata', isset($r['body']['gateway']['request_id'], $r['body']['gateway']['latency_ms']));

$h = $g->handle('GET', '/api/history?limit=5');
check('history stores the prediction', $h['body']['count'] === 1 && $h['body']['items'][0]['prediction'] === 'attack');
check('history keeps attack probability and novelty flag',
    abs($h['body']['items'][0]['attack_probability'] - 0.986881) < 1e-9 && $h['body']['items'][0]['novelty_flagged'] === true);

[$g, $ml] = gateway();
foreach (['' => 'empty body', 'not-json' => 'invalid JSON', '[1,2,3]' => 'JSON list', '{}' => 'empty object'] as $body => $label) {
    $r = $g->handle('POST', '/api/predict', (string) $body);
    check("predict rejects $label with 400", $r['status'] === 400);
}
check('invalid bodies never reach the ML service', $ml->calls === []);

$tooMany = json_encode(array_fill_keys(array_map(fn($i) => "f$i", range(1, 101)), 1));
check('predict rejects more than 100 fields', $g->handle('POST', '/api/predict', $tooMany)['status'] === 400);

[$g] = gateway(new FakeMl(true, 400));
$r = $g->handle('POST', '/api/predict', $valid);
check('ML schema errors pass through as 400', $r['status'] === 400 && $r['body']['missing'] === ['duration']);
check('rejected predictions are not logged', $g->handle('GET', '/api/history')['body']['count'] === 0);

[$g] = gateway(new FakeMl(false));
check('predict returns 502 when the ML service is down', $g->handle('POST', '/api/predict', $valid)['status'] === 502);

[$g] = gateway();
$r = $g->handle('OPTIONS', '/api/predict');
check('CORS preflight returns 204', $r['status'] === 204 && $r['body'] === null);
check('CORS headers name the allowed origin', $r['headers']['Access-Control-Allow-Origin'] === 'http://localhost:4200');
check('CORS allows POST with JSON', str_contains($r['headers']['Access-Control-Allow-Methods'], 'POST')
    && $r['headers']['Access-Control-Allow-Headers'] === 'Content-Type');
check('unknown path returns 404', $g->handle('GET', '/api/nothing')['status'] === 404);
$r = $g->handle('GET', '/api/predict');
check('wrong method returns 405 with Allow header', $r['status'] === 405 && $r['headers']['Allow'] === 'POST');
check('limit is clamped to 1..100', Gateway::parseLimit('500') === 100 && Gateway::parseLimit('0') === 1
    && Gateway::parseLimit('abc') === 20);

echo "\n$count tests, $failures failed\n";
exit($failures === 0 ? 0 : 1);
