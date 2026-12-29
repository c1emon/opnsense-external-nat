<?php

namespace Clemon\ExternalNat;

/** Recent address evidence, scoped to one logical interface and its configured device. */
final class AddressHistory
{
    // One scheduled minute plus worker jitter. A confirmed outage is not a missed sample.
    private const MAX_GAP_MS = 90000;

    public static function evaluate(array $state, array $facts, array $previous, bool $poll): array
    {
        $now = $facts['monotonic'] ?? null;
        $boot = $facts['boot'] ?? null;
        $interface = $state['interface'];
        $device = $facts['device'];
        $last = $previous['now'] ?? null;
        $wait = $state['stabilitySeconds'] * 1000;
        if (($previous['wait'] ?? null) !== $wait || ($previous['boot'] ?? null) !== $boot || ($previous['interface'] ?? null) !== $interface
            || ($previous['device'] ?? null) !== $device
            || !is_int($last) || !is_int($now) || $last < 0 || $last > $now || $now - $last > self::MAX_GAP_MS
            || !is_array($previous['since'] ?? null) || !is_array($previous['deadlines'] ?? null)
            || !is_array($previous['absent'] ?? null) || !is_array($previous['seen'] ?? null)) {
            $previous = [];
            $last = $now;
        }

        $next = compact('boot', 'interface', 'device', 'wait') + ['now' => $poll ? $now : $last,
            'since' => [], 'deadlines' => [], 'absent' => [], 'seen' => []];
        $dynamic = [];
        foreach (StaticProfile::FAMILIES as $family) {
            // The probe must attest to this sample. Its session identifier is not an address identity.
            $candidates = $facts['dynamicAddresses'][$family] ?? null;
            if (!is_int($now) || $now < 0 || !is_string($boot) || $boot === ''
                || ($facts['bindingKnown'][$family] ?? false) !== true || !is_array($candidates)
                || !in_array($facts['link'] ?? null, ['Up', 'Down'], true)) {
                $dynamic[$family] = null;
                continue;
            }
            $addresses = $facts['link'] === 'Down' ? [] : $candidates;
            $dynamic[$family] = self::family($family, $addresses, $state['rules'], $facts, $previous, $next, $poll);
        }
        return [$dynamic, $next];
    }

    private static function family(
        string $family, array $addresses, array $rules, array $facts, array $previous, array &$next, bool $poll
    ): array {
        $now = $facts['monotonic'];
        $current = $eligible = [];
        foreach ($addresses as $ip) {
            $category = IpAddress::category($ip);
            if ($category === null || ($family === 'IPv6' && $category !== 'GlobalUnicast')) {
                continue;
            }
            $current[$ip] = true;
            if (DynamicPolicy::allowsAddress($rules, $family, $ip)) {
                $eligible[$ip] = true;
            }
        }
        // Compare with the last nonempty group. A read can remove evidence,
        // but never make a new address count as a continuing peer.
        $seen = $previous['seen'][$family] ?? [];
        if (!is_array($seen)) {
            $previous = $seen = [];
        }
        $next['seen'][$family] = $poll ? $current : array_intersect_key($seen, $current);
        $presentBefore = array_intersect_key($seen, $previous['since'] ?? []);
        if (array_diff_key($current, $seen) && !array_intersect_key($eligible, $presentBefore)) {
            // A replacement, even one outside the grants, is negative evidence.
            $previous = [];
        } elseif (!$eligible) {
            // A permanent out-of-scope alias does not itself replace a lost address.
            $next['seen'][$family] += $presentBefore;
        }
        self::retain($family, $rules, $facts, $previous, $next, $eligible, $poll);

        $result = [];
        foreach ($eligible as $ip => $_) {
            $result[$ip] = 'Stabilizing';
            if (!isset($next['since'][$ip])) {
                if (!$poll) {
                    continue;
                }
                $next['since'][$ip] = $now;
            }
            $expiry = $next['deadlines'][$ip] ?? -1;
            $limit = $facts['deadlines'][$ip] ?? -1;
            $next['deadlines'][$ip] = $poll ? $limit : self::earlier($expiry, $limit);
            if (!isset($next['absent'][$ip]) && $next['now'] - $next['since'][$ip] >= $next['wait']) {
                $result[$ip] = 'Available';
            }
        }
        return $result;
    }

    private static function retain(
        string $family, array $rules, array $facts, array $previous, array &$next, array $eligible, bool $poll
    ): void {
        $now = $facts['monotonic'];
        $last = $previous['now'] ?? $now;
        foreach ($previous['since'] ?? [] as $ip => $start) {
            $expiry = $previous['deadlines'][$ip] ?? null;
            if (!is_string($ip) || !DynamicPolicy::allowsAddress($rules, $family, $ip)
                || !is_int($start) || $start < 0 || $start > $last || !is_int($expiry)
                || ($expiry !== -1 && $expiry <= intdiv($now, 1000))) {
                continue;
            }
            if (!isset($eligible[$ip]) || (!$poll && isset($previous['absent'][$ip]))) {
                // An absence can preserve a completed wait, never finish a partial one.
                if ($last - $start < $next['wait']) {
                    continue;
                }
                // A negative observation can shorten the old IPv6 lifetime, never extend it.
                $expiry = self::earlier($expiry, $facts['deadlines'][$ip] ?? -1);
                if ($expiry !== -1 && $expiry <= intdiv($now, 1000)) {
                    continue;
                }
                $next['absent'][$ip] = true;
            }
            $next['since'][$ip] = $start;
            $next['deadlines'][$ip] = $expiry;
        }
    }

    private static function earlier(int $old, int $current): int
    {
        return $old === -1 ? $current : ($current === -1 ? $old : min($old, $current));
    }
}
