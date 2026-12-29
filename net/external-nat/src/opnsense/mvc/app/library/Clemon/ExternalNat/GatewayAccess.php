<?php

namespace Clemon\ExternalNat;

/** Volatile time of the last gateway request reaching the worker, never an identity or health check. */
final class GatewayAccess
{
    public function __construct(private readonly string $path = '/var/run/external-nat.last-access')
    {
    }

    public function last(): ?int
    {
        try {
            clearstatcache(true, $this->path);
            $info = @lstat($this->path);
            if ($info && $info['mode'] === 0100600 && $info['uid'] === 0 && $info['nlink'] === 1
                && $info['mtime'] > 0 && $info['mtime'] <= time()) {
                return $info['mtime'];
            }
        } catch (\Throwable) {
            // The timestamp is optional, including during boot.
        }
        return null;
    }

    public function record(): void
    {
        $mask = umask(0077);
        try {
            if (file_exists($this->path) || is_link($this->path)) {
                $previous = $this->last();
                if ($previous !== null && $previous < time()) {
                    @touch($this->path);
                }
            } elseif ($file = @fopen($this->path, 'xe')) {
                fclose($file);
            }
        } catch (\Throwable) {
            // Never block a gateway request on telemetry.
        } finally {
            umask($mask);
        }
    }
}
