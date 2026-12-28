<?php

namespace Clemon\ExternalNat;

/** Single-entry static DNAT. Never combine unrelated grants across families. */
final class StaticProfile
{
    public const CAPABILITY = ['mode' => 'DNAT', 'addressType' => 'Static'];
    public const FAMILIES = ['IPv4', 'IPv6'];
    public const COMBINATIONS = ['IPv4/TCP', 'IPv4/UDP', 'IPv6/TCP', 'IPv6/UDP'];
    public const PROTOCOLS = ['TCP', 'UDP'];
    public const RULE_FIELDS = [
        'families' => self::FAMILIES, 'modes' => [self::CAPABILITY['mode']],
        'protocols' => self::PROTOCOLS, 'addressTypes' => [self::CAPABILITY['addressType']],
    ];

    public static function supports(array $entry): bool
    {
        foreach (self::CAPABILITY as $field => $value) {
            if (($entry[$field] ?? null) !== $value) {
                return false;
            }
        }
        return in_array($entry['family'] ?? null, self::FAMILIES, true)
            && in_array($entry['protocol'] ?? null, self::PROTOCOLS, true);
    }

    public static function enabled(array $rule): bool
    {
        if (($rule['enabled'] ?? null) !== true) {
            return false;
        }
        foreach (self::RULE_FIELDS as $field => $allowed) {
            if (!is_array($rule[$field] ?? null) || !$rule[$field]) {
                return false;
            }
            foreach ($rule[$field] as $value) {
                if (!in_array($value, $allowed, true)) {
                    return false;
                }
            }
        }
        return true;
    }

    /** Canonical union for discovery only. Authorization still requires one complete rule. */
    public static function combinations(array $rules): array
    {
        $enabled = [];
        foreach ($rules as $rule) {
            if (!self::enabled($rule)) {
                continue;
            }
            foreach ($rule['families'] as $family) {
                foreach ($rule['protocols'] as $protocol) {
                    $enabled[$family . '/' . $protocol] = true;
                }
            }
        }
        return array_values(array_intersect(self::COMBINATIONS, array_keys($enabled)));
    }

    public static function authorized(array $rules): bool
    {
        return self::combinations($rules) !== [];
    }

    public static function profiles(array $enabled, array $verified): array
    {
        $profiles = [];
        foreach (array_intersect(self::COMBINATIONS, $enabled, $verified) as $combination) {
            [$family, $protocol] = explode('/', $combination);
            $profiles[] = ['family' => $family, 'mode' => self::CAPABILITY['mode'],
                'protocol' => $protocol, 'addressType' => self::CAPABILITY['addressType'], 'multipleExternalEntries' => []];
        }
        return $profiles;
    }
}
