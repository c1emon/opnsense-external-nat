<?php

namespace Clemon\ExternalNat;

/** A declaration may have no address. A concrete address still needs one complete rule. */
final class DynamicPolicy
{
    public static function grants(array $state, array $entry): array
    {
        $family = $entry['family'];
        if ($entry['interface'] !== $state['interface'] || !MappingEntry::valid((object)$entry)
            || $entry['addressType'] !== 'Dynamic' || IpAddress::category($entry['targetAddress']) === null) {
            return [];
        }
        $matches = [];
        foreach ($state['rules'] as $rule) {
            if (!StaticProfile::enabled($rule) || !in_array('Dynamic', $rule['addressTypes'], true)
                || !in_array($family, $rule['families'], true) || !in_array($entry['protocol'], $rule['protocols'], true)
                || !StaticPolicy::matchesPort($rule['externalPorts'], $entry['externalPort'])
                || !StaticPolicy::matchesPort($rule['targetPorts'] ?? ['*'], $entry['targetPort'])
                || (isset($rule['targetCIDRs']) && !IpAddress::contains($rule['targetCIDRs'], $entry['targetAddress']))) {
                continue;
            }
            $categories = array_intersect($rule['addressCategories'], $family === 'IPv6'
                ? ['GlobalUnicast'] : ['Private', 'Shared', 'GlobalUnicast']);
            if (!$categories) {
                continue;
            }
            foreach ($rule['externalCIDRs'] ?? [$family === 'IPv6' ? '2000::/3' : '0.0.0.0/0'] as $range) {
                if (IpAddress::family(explode('/', $range)[0]) === $family
                    && IpAddress::possible($range, $categories, $entry['targetAddress'])) {
                    $matches[] = $rule;
                    break;
                }
            }
        }
        return $matches;
    }

    public static function allows(array $grants, array $entry, string $ip): bool
    {
        return $ip !== $entry['targetAddress'] && self::allowsAddress($grants, $entry['family'], $ip);
    }

    /** Discovery checks just the address scope. A mapping must first narrow the rules with grants(). */
    public static function allowsAddress(array $rules, string $family, string $ip): bool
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

    /** Evaluate uniqueness before stability, sharing, conflicts or capacity. */
    public static function candidates(array $grants, array $entry, ?array $facts): ?array
    {
        $observed = $facts['dynamic'][$entry['family']] ?? null;
        if ($observed === null) {
            return null;
        }
        $selected = array_filter($observed, static fn($ip) => self::allows($grants, $entry, $ip), ARRAY_FILTER_USE_KEY);
        uksort($selected, static fn($a, $b) => strcmp(inet_pton($a), inet_pton($b)));
        return $selected;
    }
}
