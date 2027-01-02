<?php
namespace Clemon\ExternalNat;

/** OPNsense 26.7 filter_configure_sync holds LOCK_EX on this file until load or fallback. */
final class FilterLock
{
    public const PATH = '/tmp/rules.debug';

    /** The asynchronous worker checks for idle first. Each operation still takes its own shared lock. */
    public static function awaitIdle(string $path = self::PATH, int $waitMs = 3000): void
    {
        $deadline = hrtime(true) + 1000000 * $waitMs;
        while (true) {
            try {
                fclose(self::acquire($path));
                return;
            } catch (FilterBusy $error) {
                if (hrtime(true) >= $deadline) {
                    throw $error;
                }
                usleep(50000);
            }
        }
    }

    /** Never create or read the rules file. The caller closes the handle, without LOCK_UN. */
    public static function acquire(string $path = self::PATH)
    {
        clearstatcache(true, $path);
        $before = @lstat($path);
        if (!$before || $before['mode'] !== 0100600 || $before['uid'] !== 0 || $before['nlink'] !== 1) {
            throw new FilterUnavailable('Unsafe filter lock file');
        }
        $file = @fopen($path, 're');
        if (!$file) {
            throw new FilterUnavailable('Cannot open filter lock');
        }
        try {
            if (!flock($file, LOCK_SH | LOCK_NB, $busy)) {
                throw $busy ? new FilterBusy('Firewall reload in progress') : new FilterUnavailable('Filter lock unavailable');
            }
            $opened = fstat($file);
            clearstatcache(true, $path);
            $current = @lstat($path);
            foreach (['dev', 'ino', 'uid', 'mode', 'nlink'] as $key) {
                if ($before[$key] !== ($opened[$key] ?? null) || $before[$key] !== ($current[$key] ?? null)) {
                    throw new FilterUnavailable('Changed filter lock file');
                }
            }
            return $file;
        } catch (\Throwable $error) {
            fclose($file);
            throw $error;
        }
    }
}
