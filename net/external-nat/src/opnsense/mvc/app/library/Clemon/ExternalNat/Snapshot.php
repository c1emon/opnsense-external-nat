<?php

namespace Clemon\ExternalNat;

use OPNsense\Core\Backend;

final class Snapshot
{
    public static function fetch(): ?array
    {
        try {
            $raw = (new Backend())->configdRun('external-nat snapshot', false, 10);
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) {
            return null;
        }
        if (
            !is_array($data) || array_key_exists('error', $data)
            || !is_string($data['revision'] ?? null)
            || !preg_match('/^(0|[1-9][0-9]*)$/D', $data['revision'])
            || !is_int($data['maxMappings'] ?? null)
            || $data['maxMappings'] < 0
            || !is_int($data['maxEndpoints'] ?? null) || $data['maxEndpoints'] < 0
            || !is_bool($data['registerAnchors'] ?? null)
            || !is_string($data['interface'] ?? null) || !is_bool($data['authorized'] ?? null)
            || !is_string($data['pluginVersion'] ?? null) || $data['pluginVersion'] === ''
            || !is_string($data['platformVersion'] ?? null) || $data['platformVersion'] === ''
        ) {
            return null;
        }
        return $data;
    }
}
