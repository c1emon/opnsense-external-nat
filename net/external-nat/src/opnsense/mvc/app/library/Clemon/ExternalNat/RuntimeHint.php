<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** Ephemeral observation cache, accessed under the operation lock. Never grants authorization. */
final class RuntimeHint
{
    public function __construct(private readonly string $path)
    {
    }

    public function get(): array
    {
        clearstatcache(true, $this->path);
        if (!file_exists($this->path)) {
            return [];
        }
        if (is_link($this->path) || fileowner($this->path) !== 0 || fileperms($this->path) !== 0100600) {
            throw new StorageUnavailable('Unsafe observation cache');
        }
        $hint = json_decode((string)file_get_contents($this->path), true, 5);
        if (!is_array($hint)) {
            return [];
        }
        clearstatcache(true, $this->path . '.new');
        if (file_exists($this->path . '.new')) {
            $hint['token'] = null;
        }
        return $hint;
    }

    public function set(array $fields): void
    {
        $raw = json_encode($fields, JSON_THROW_ON_ERROR);
        $file = $this->path . '.new';
        if (@file_put_contents($file, $raw) !== strlen($raw) || !@rename($file, $this->path)) {
            // A stale token must not survive a failed invalidation. A leftover .new
            // also tells readers to distrust the old token if unlink is unavailable.
            @unlink($this->path);
            throw new StorageUnavailable('Cannot update observation cache');
        }
    }

    public function reset(): void
    {
        if (file_exists($this->path) && !unlink($this->path)) {
            throw new RuntimeException('Cannot reset observation cache');
        }
    }

    public function token(string $revision): ?string
    {
        $hint = $this->get();
        return ($hint['revision'] ?? null) === $revision ? ($hint['token'] ?? null) : null;
    }

    public function sample(string $revision, string $part, ?array $data, bool $outage = false): ?string
    {
        $before = $hint = $this->get();
        $digest = $data === null ? null : hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        if (($hint['revision'] ?? null) !== $revision || ($hint[$part] ?? null) !== $digest || !$digest) {
            $hint['token'] = null;
        }
        $hint[$part] = $digest;
        if ($part === 'pf' && $outage) {
            $hint['pfUnavailable'] = true;
        }
        if ($part === 'runtime' && $digest) {
            unset($hint['pfUnavailable']);
            $hint['revision'] = $revision;
            $hint['token'] ??= bin2hex(random_bytes(16));
        }
        if ($hint !== $before) {
            $this->set($hint);
        }
        return $hint['token'];
    }
}
