<?php

namespace Clemon\ExternalNat;

/** 26.7 local audit output. No inference from configuration contents or timestamps. */
final class RestoreAudit
{
    public static function latest(): ?string
    {
        $file = realpath('/var/log/audit/latest.log');
        if (!$file || !preg_match('~^/var/log/audit/audit_[0-9]{8}\.log$~D', $file)
            || fileowner($file) !== 0 || fileperms($file) !== 0100600) {
            return null;
        }
        $stream = @fopen($file, 'rb');
        if (!$stream) {
            return null;
        }
        try {
            $size = fstat($stream)['size'];
            if ($size > 262144) {
                fseek($stream, -262144, SEEK_END);
                fgets($stream);
            }
            return self::detect((string)stream_get_contents($stream, 262144));
        } finally {
            fclose($stream);
        }
    }

    public static function detect(string $log): ?string
    {
        $attempts = [];
        $last = null;
        $lines = explode("\n", $log);
        array_pop($lines);
        foreach ($lines as $line) {
            if (!preg_match('/^<171>1 \S+ (\S+ audit [0-9]+) - \[meta sequenceId="[0-9]+"\] (.*)$/D', $line, $m)) {
                continue;
            }
            if ($m[2] === 'No valid config.xml found, attempting last known config restore.') {
                $attempts[$m[1]] = true;
            } elseif (isset($attempts[$m[1]]) && preg_match('~^restored /conf/backup/config-[0-9]+(?:\.[0-9]+)?\.xml$~D', $m[2])) {
                $last = hash('sha256', $line);
                unset($attempts[$m[1]]);
            }
        }
        return $last;
    }
}
