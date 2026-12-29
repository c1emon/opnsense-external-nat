<?php

namespace Clemon\ExternalNat;

/** Acknowledgement of the fixed synchronous action only. Verify both PF hooks separately. */
final class NativeReload
{
    public static function run(): bool
    {
        exec('/bin/timeout -k 1 20 /usr/local/sbin/configctl filter reload 2>/dev/null', $lines, $code);
        return $code === 0 && $lines === ['OK'];
    }
}
