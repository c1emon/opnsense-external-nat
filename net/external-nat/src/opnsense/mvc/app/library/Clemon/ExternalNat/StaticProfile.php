<?php

namespace Clemon\ExternalNat;

/** A key always represents all four dimensions of one grant. */
final class StaticProfile
{
    public const FAMILIES = ['IPv4', 'IPv6'];
    public const COMBINATIONS = [
        'IPv4/DNAT/TCP/Static', 'IPv4/DNAT/UDP/Static', 'IPv6/DNAT/TCP/Static', 'IPv6/DNAT/UDP/Static',
        'IPv6/Firewall/TCP/Direct', 'IPv6/Firewall/UDP/Direct',
        'IPv4/DNAT/TCP/Dynamic', 'IPv4/DNAT/UDP/Dynamic', 'IPv6/DNAT/TCP/Dynamic', 'IPv6/DNAT/UDP/Dynamic',
    ];
    public const PROTOCOLS = ['TCP', 'UDP'];
    public const RULE_FIELDS = [
        'families' => self::FAMILIES, 'modes' => ['DNAT', 'Firewall'],
        'protocols' => self::PROTOCOLS, 'addressTypes' => ['Static', 'Direct', 'Dynamic'],
    ];

    public static function supports(array $entry): bool
    {
        $values = [$entry['family'] ?? null, $entry['mode'] ?? null,
            $entry['protocol'] ?? null, $entry['addressType'] ?? null];
        return count(array_filter($values, 'is_string')) === 4 && in_array(implode('/', $values), self::COMBINATIONS, true);
    }

    /** Reject the whole rule if any product of the fields would be unsupported. */
    public static function ruleKeys(array $rule): array
    {
        $keys = [''];
        foreach (self::RULE_FIELDS as $field => $allowed) {
            if (!is_array($rule[$field] ?? null) || !$rule[$field] || !array_is_list($rule[$field])) {
                return [];
            }
            $next = [];
            foreach ($rule[$field] as $value) {
                if (!in_array($value, $allowed, true)) {
                    return [];
                }
                foreach ($keys as $key) {
                    $next[$key === '' ? $value : "$key/$value"] = true;
                }
            }
            $keys = array_keys($next);
        }
        return array_diff($keys, self::COMBINATIONS) ? [] : $keys;
    }

    public static function enabled(array $rule): bool
    {
        return ($rule['enabled'] ?? null) === true && self::ruleKeys($rule);
    }

    /** Canonical union for discovery only. Authorization still requires one complete rule. */
    public static function combinations(array $rules): array
    {
        $enabled = [];
        foreach ($rules as $rule) {
            if (($rule['enabled'] ?? null) === true) {
                $enabled += array_fill_keys(self::ruleKeys($rule), true);
            }
        }
        return array_values(array_intersect(self::COMBINATIONS, array_keys($enabled)));
    }

    public static function authorized(array $rules): bool
    {
        return self::combinations($rules) !== [];
    }

    public static function profiles(array $enabled, array $verified, array $sharing = [], array $verifiedSharing = []): array
    {
        $allowed = StaticSharing::intersection($sharing, $verifiedSharing);
        $profiles = [];
        foreach (array_intersect(self::COMBINATIONS, $enabled, $verified) as $combination) {
            [$family, $mode, $protocol, $addressType] = explode('/', $combination);
            $profiles[] = compact('family', 'mode', 'protocol', 'addressType')
                + ['multipleExternalEntries' => $allowed[$combination] ?? []];
        }
        return $profiles;
    }
}
