<?php

namespace Clemon\ExternalNat;

/** Static IPv4 DNAT has two independent single-entry execution profiles. */
final class StaticProfile
{
    public const CAPABILITY = ['family' => 'IPv4', 'mode' => 'DNAT', 'addressType' => 'Static'];
    public const PROTOCOLS = ['TCP', 'UDP'];
    public const RULE_FIELDS = [
        'families' => [self::CAPABILITY['family']], 'modes' => [self::CAPABILITY['mode']],
        'protocols' => self::PROTOCOLS, 'addressTypes' => [self::CAPABILITY['addressType']],
    ];

    public static function supports(array $entry): bool
    {
        foreach (self::CAPABILITY as $field => $value) {
            if (($entry[$field] ?? null) !== $value) {
                return false;
            }
        }
        return in_array($entry['protocol'] ?? null, self::PROTOCOLS, true);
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
    public static function protocols(array $rules): array
    {
        $enabled = [];
        foreach ($rules as $rule) {
            if (self::enabled($rule)) {
                foreach ($rule['protocols'] as $protocol) {
                    $enabled[$protocol] = true;
                }
            }
        }
        return array_values(array_intersect(self::PROTOCOLS, array_keys($enabled)));
    }

    public static function authorized(array $rules): bool
    {
        return self::protocols($rules) !== [];
    }

    public static function profiles(array $enabled, array $verified): array
    {
        $profiles = [];
        foreach (self::PROTOCOLS as $protocol) {
            if (in_array($protocol, $enabled, true) && in_array($protocol, $verified, true)) {
                $profiles[] = ['family' => self::CAPABILITY['family'], 'mode' => self::CAPABILITY['mode'],
                    'protocol' => $protocol, 'addressType' => self::CAPABILITY['addressType'], 'multipleExternalEntries' => []];
            }
        }
        return $profiles;
    }
}
