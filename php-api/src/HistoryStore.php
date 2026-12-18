<?php
declare(strict_types=1);

namespace IdsGateway;

/**
 * Keeps a short audit log of predictions in SQLite.
 * Only the outcome is stored, never the 40 input features.
 */
final class HistoryStore
{
    private \PDO $db;

    public function __construct(string $path)
    {
        if ($path !== ':memory:') {
            $dir = dirname($path);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
        }
        $this->db = new \PDO('sqlite:' . $path);
        $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS predictions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                created_at TEXT NOT NULL,
                request_id TEXT NOT NULL,
                prediction TEXT NOT NULL,
                attack_probability REAL,
                anomaly_score REAL,
                novelty_flagged INTEGER NOT NULL DEFAULT 0,
                model_version TEXT,
                latency_ms REAL NOT NULL
            )'
        );
    }

    public function add(string $requestId, array $result, float $latencyMs): void
    {
        $classes = $result['classes'] ?? [];
        $probabilities = $result['probabilities'] ?? [];
        $index = is_array($classes) ? array_search('attack', $classes, true) : false;
        $attackProbability = ($index !== false && isset($probabilities[$index]))
            ? (float) $probabilities[$index] : null;
        $novelty = is_array($result['novelty'] ?? null) ? $result['novelty'] : [];

        $statement = $this->db->prepare(
            'INSERT INTO predictions (created_at, request_id, prediction, attack_probability,
                anomaly_score, novelty_flagged, model_version, latency_ms)
             VALUES (:created_at, :request_id, :prediction, :attack_probability,
                :anomaly_score, :novelty_flagged, :model_version, :latency_ms)'
        );
        $statement->execute([
            ':created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ':request_id' => $requestId,
            ':prediction' => (string) ($result['prediction'] ?? 'unknown'),
            ':attack_probability' => $attackProbability,
            ':anomaly_score' => isset($novelty['anomaly_score']) ? (float) $novelty['anomaly_score'] : null,
            ':novelty_flagged' => !empty($novelty['flagged']) ? 1 : 0,
            ':model_version' => isset($result['model_version']) ? (string) $result['model_version'] : null,
            ':latency_ms' => round($latencyMs, 2),
        ]);
    }

    /** Newest first. */
    public function recent(int $limit): array
    {
        $statement = $this->db->prepare(
            'SELECT created_at, request_id, prediction, attack_probability, anomaly_score,
                    novelty_flagged, model_version, latency_ms
             FROM predictions ORDER BY id DESC LIMIT :limit'
        );
        $statement->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['novelty_flagged'] = (bool) $row['novelty_flagged'];
            foreach (['attack_probability', 'anomaly_score', 'latency_ms'] as $key) {
                $row[$key] = $row[$key] === null ? null : (float) $row[$key];
            }
        }
        return $rows;
    }

    public function count(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM predictions')->fetchColumn();
    }
}
