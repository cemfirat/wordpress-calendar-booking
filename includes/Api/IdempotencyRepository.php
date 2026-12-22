<?php
namespace Wpcb\Api;

use Wpcb\Security\SecretBox;
use Wpcb\Support\Time;

final class IdempotencyRepository {
    private string $table;
    private SecretBox $secrets;

    public function __construct(?SecretBox $secrets = null) {
        global $wpdb;
        $this->table = $wpdb->prefix . 'wpcb_api_idempotency';
        $this->secrets = $secrets ?: new SecretBox();
    }

    public function find(string $scopeKey): ?object {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->table} WHERE scope_key = %s LIMIT 1",
            $scopeKey
        ));
        return $row ?: null;
    }

    /**
     * @param list<list<string>> $secretPaths Response paths holding secrets; they are persisted only as SecretBox ciphertext.
     */
    public function store(string $scopeKey, string $requestHash, int $statusCode, $response, array $secretPaths = []): bool {
        global $wpdb;
        $now = Time::formatUtc(Time::nowUtc());
        foreach ($secretPaths as $path) {
            $response = $this->transformSecret($response, $path, function (string $plain) {
                $sealed = $this->secrets->encrypt($plain);
                return is_wp_error($sealed) ? null : $sealed;
            });
        }
        $inserted = $wpdb->insert($this->table, [
            'scope_key' => $scopeKey,
            'request_hash' => $requestHash,
            'status_code' => max(100, min(599, $statusCode)),
            'response_json' => wp_json_encode($response),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if ($inserted !== false) {
            return true;
        }
        $existing = $this->find($scopeKey);
        return $existing && hash_equals((string)$existing->request_hash, $requestHash);
    }

    /**
     * Decode a stored response and restore its sealed secrets. A value that fails
     * authentication (including pre-encryption cleartext) is omitted, never returned.
     *
     * @param list<list<string>> $secretPaths
     */
    public function response(object $row, array $secretPaths = []) {
        $response = json_decode((string)$row->response_json, true);
        foreach ($secretPaths as $path) {
            $response = $this->transformSecret($response, $path, fn(string $sealed) => $this->secrets->decrypt($sealed));
        }
        return $response;
    }

    private function transformSecret($value, array $path, callable $transform) {
        $key = array_shift($path);
        if (!is_array($value) || $key === null || !array_key_exists($key, $value)) {
            return $value;
        }
        if ($path) {
            $value[$key] = $this->transformSecret($value[$key], $path, $transform);
            return $value;
        }
        $result = is_string($value[$key]) && $value[$key] !== '' ? $transform($value[$key]) : null;
        if (is_string($result) && $result !== '') {
            $value[$key] = $result;
        } else {
            unset($value[$key]);
        }
        return $value;
    }
}
