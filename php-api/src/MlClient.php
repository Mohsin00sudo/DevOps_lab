<?php
declare(strict_types=1);

namespace IdsGateway;

/** Thrown when the Python ML service cannot be reached. */
final class MlUnavailable extends \RuntimeException
{
}

/** What the gateway needs from the ML service. Tests swap in a fake. */
interface MlClientInterface
{
    /** @return array{0:int,1:array} HTTP status and decoded JSON body */
    public function get(string $path): array;

    /** @return array{0:int,1:array} HTTP status and decoded JSON body */
    public function postJson(string $path, array $payload): array;
}

/** Talks to the Flask ML service over HTTP with the curl extension. */
final class HttpMlClient implements MlClientInterface
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly int $timeoutSeconds = 30,
    ) {
    }

    public function get(string $path): array
    {
        return $this->request('GET', $path, null);
    }

    public function postJson(string $path, array $payload): array
    {
        return $this->request('POST', $path, json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function request(string $method, string $path, ?string $body): array
    {
        $handle = curl_init(rtrim($this->baseUrl, '/') . $path);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            // Never send traffic for the internal service through a proxy.
            CURLOPT_NOPROXY => '*',
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($handle, $options);
        $raw = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($raw === false || $status === 0) {
            throw new MlUnavailable('ML service unreachable: ' . $error);
        }
        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            throw new MlUnavailable('ML service returned a non-JSON response');
        }
        return [$status, $decoded];
    }
}
