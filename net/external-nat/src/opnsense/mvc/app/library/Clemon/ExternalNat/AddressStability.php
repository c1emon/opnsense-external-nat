<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** Volatile continuity evidence. All accesses run under the gateway operation lock. */
final class AddressStability
{
    public const WAIT_MS = 60000;
    private bool $invalid = false;

    public function __construct(private readonly string $path)
    {
    }

    private static function enabled(array $state): bool
    {
        foreach ($state['rules'] as $rule) {
            if (in_array('Dynamic', $rule['addressTypes'], true) && StaticProfile::enabled($rule)) {
                return true;
            }
        }
        return false;
    }

    /** The output parameter is for restrictions only, even when writing continuity fails. */
    public function poll(array $state, callable $collect, ?array &$observed = null): ?array
    {
        $observed = null;
        $previous = $this->load();
        // Consume old evidence before probing. An interrupted poll cannot preserve an old grant.
        $this->invalidate();
        if (!self::enabled($state)) {
            return null;
        }
        $facts = $collect($state['interface']);
        [$facts['dynamic'], $next] = AddressHistory::evaluate($state, $facts, $previous, true);
        $observed = $facts;
        $this->save($next);
        return $facts;
    }

    public function blocked(): bool
    {
        return $this->invalid;
    }

    private function invalidate(): void
    {
        $this->invalid = true;
        clearstatcache(true, $this->path);
        if ((file_exists($this->path) || is_link($this->path)) && !@unlink($this->path)) {
            $this->discardStale();
            throw new RuntimeException('Cannot invalidate address continuity');
        }
        $this->invalid = false;
    }

    /** A new process will not inherit $invalid. Never truncate a link target. */
    private function discardStale(): void
    {
        $stat = @lstat($this->path);
        if (!$stat || $stat['mode'] !== 0100600 || $stat['uid'] !== 0) {
            return; // load() already rejects these.
        }
        $discard = $this->path . '.discard.' . bin2hex(random_bytes(8));
        if (@rename($this->path, $discard)) {
            @unlink($discard);
            return;
        }
        // Directory operations may be denied while the private cache is writable.
        if ($stat['nlink'] === 1 && ($file = @fopen($this->path, 'r+e'))) {
            try {
                $opened = fstat($file);
                if ($opened && $opened['dev'] === $stat['dev'] && $opened['ino'] === $stat['ino']
                    && $opened['nlink'] === 1 && @ftruncate($file, 0)) {
                    return;
                }
            } finally {
                fclose($file);
            }
        }
        syslog(LOG_CRIT, 'External NAT cannot discard stale address continuity. Isolate gateway.');
    }

    private function save(array $next): void
    {
        if (!$next['since']) {
            return;
        }
        $raw = json_encode($next, JSON_THROW_ON_ERROR);
        $mask = umask(0077);
        try {
            $file = @fopen($this->path, 'xe');
        } finally {
            umask($mask);
        }
        if (!$file) {
            throw new RuntimeException('Cannot create address continuity file');
        }
        try {
            if (fwrite($file, $raw) !== strlen($raw) || !fflush($file)) {
                throw new RuntimeException('Cannot save address continuity');
            }
        } finally {
            fclose($file);
        }
    }

    private function load(): array
    {
        clearstatcache(true, $this->path);
        if ($this->invalid || is_link($this->path) || !is_file($this->path) || fileowner($this->path) !== 0
            || fileperms($this->path) !== 0100600) {
            return [];
        }
        $raw = @file_get_contents($this->path);
        $data = $raw === false ? null : json_decode($raw, true, 8);
        // Only accept the canonical form emitted above, including unique keys.
        return is_array($data) && json_encode($data) === $raw ? $data : [];
    }

    public function checkDevice(?string $device): void
    {
        $previous = $this->load();
        if ($previous && ($device === null || ($previous['device'] ?? null) !== $device)) {
            $this->invalidate();
        }
    }

    public function observe(array $state, callable $collect, ?array &$observed = null): array
    {
        $observed = null;
        try {
            $facts = $collect($state['interface']);
        } catch (\Throwable $error) {
            $this->invalidate();
            throw $error;
        }
        return $this->read($state, $facts, $observed);
    }

    /** Reads can invalidate past evidence but never start a clock or extend its deadline. */
    public function read(array $state, array $facts, ?array &$observed = null): array
    {
        $observed = null;
        $previous = $this->load();
        [$facts['dynamic'], $next] = AddressHistory::evaluate($state, $facts, $previous, false);
        $observed = $facts;
        if ($previous && $previous !== $next) {
            $this->invalidate();
            $this->save($next);
        }
        return $facts;
    }

    public static function allowed(array $rules, string $family, string $ip): bool
    {
        if (IpAddress::family($ip) !== $family || ($family === 'IPv6' && IpAddress::category($ip) !== 'GlobalUnicast')) {
            return false;
        }
        foreach ($rules as $rule) {
            if (in_array('Dynamic', $rule['addressTypes'], true) && StaticPolicy::allowsAddress($rule, $ip)) {
                return true;
            }
        }
        return false;
    }
}
