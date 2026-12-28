<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** Validate a pair of probe readings against the configuration on both sides. */
trait InterfaceSample
{
    /** Compare complete kernel samples, never infer loss from an unstable observation. */
    public static function collect(callable $binding, callable $readPair): array
    {
        $before = $binding();
        $lines = explode("\n", $readPair($before['device']), 3);
        // Each line must fit the original single-read budget including its newline.
        if (($lines[2] ?? null) !== '' || strlen($lines[0]) >= 1048576 || strlen($lines[1]) >= 1048576) {
            throw new RuntimeException('Incomplete interface pair');
        }
        $first = self::decode($lines[0]);
        $last = self::decode($lines[1]);
        try {
            $after = $binding();
        } catch (\OutOfBoundsException $error) {
            throw new RuntimeException('Interface disappeared during observation', 0, $error);
        }
        if ($after['device'] !== $before['device'] || $first->index !== $last->index || $last->monotonic < $first->monotonic
            || ($first->carrier ?? null) !== ($last->carrier ?? null)
            || ($first->instance ?? null) !== ($last->instance ?? null)
            || ($first->boot ?? null) !== ($last->boot ?? null)
            || $first->link !== $last->link || $last->link === 'Unknown') {
            throw new RuntimeException('Observation changed');
        }
        // The current probe emits carrier identity only for supported Dynamic links.
        $ppp = ($last->carrier ?? null) === 'PPPoE';
        $carrierKnown = $ppp ? self::pppoeBinding($before, $after, $last)
            : (($last->carrier ?? null) === 'Ethernet' && !preg_match('/^ppp/i', $before['device'])
                && ($before['IPv4'] ?? '') !== 'pppoe' && ($after['IPv4'] ?? '') !== 'pppoe');
        $trusted = $carrierKnown
            && is_string($last->instance ?? null) && $last->instance !== ''
            && is_string($last->boot ?? null) && $last->boot !== '';
        // Routed VIPs require IPv6 on the ingress device, independently of WAN addresses.
        $ipv6Enabled = is_bool($first->ipv6Enabled ?? null) && $first->ipv6Enabled === ($last->ipv6Enabled ?? null)
            ? $first->ipv6Enabled : null;
        if ($ppp) {
            // IPv4 readiness cannot attest to IPv6CP. An inconsistent path is not a confirmed loss.
            $ipv6Enabled = !is_bool($first->pppIPv6 ?? null) || $first->pppIPv6 !== ($last->pppIPv6 ?? null)
                ? null : ($last->pppIPv6 ? $ipv6Enabled : false);
        }
        $addresses = $dynamic = $bindingKnown = $deadlines = [];
        foreach (StaticProfile::FAMILIES as $family) {
            // null means that the family could not be verified. [] means confirmed unavailable.
            $mode = $before[$family] ?? '';
            $dynamicMode = $ppp || ($family === 'IPv6' && in_array($mode, ['dhcp6', 'slaac'], true));
            $eligible = $last->link === 'Down' ? []
                : self::eligible($before, $after, $family, $first, $last, $ipv6Enabled, $deadlines);
            $addresses[$family] = $dynamicMode && $last->link !== 'Down' ? null : $eligible;
            // The instance attests only to the consistency of this pair of reads.
            $bindingKnown[$family] = $trusted && $mode === ($after[$family] ?? '');
            $dynamic[$family] = $bindingKnown[$family] ? $eligible : null;
        }
        return [
            'device' => $before['device'], 'link' => $last->link,
            // New PPP evidence is scoped to Dynamic DNAT, including when Direct is enabled elsewhere.
            'ipv6Enabled' => $ppp ? null : $ipv6Enabled, 'addresses' => $addresses,
            'dynamicAddresses' => $dynamic, 'bindingKnown' => $bindingKnown, 'deadlines' => $deadlines,
            'boot' => $trusted ? $last->boot : null, 'monotonic' => $trusted ? $last->monotonic : null,
            'observedAt' => gmdate('c', $last->observed),
        ];
    }

    private static function pppoeBinding(array $before, array $after, object $sample): bool
    {
        if (!preg_match('/^pppoe[0-9]+$/D', $before['device']) || ($before['IPv4'] ?? '') !== 'pppoe'
            || ($after['IPv4'] ?? '') !== 'pppoe' || !is_string($sample->instance ?? null)) {
            return false;
        }
        if ($sample->link === 'Down') {
            return $sample->instance === 'down';
        }
        // iface, ppp, tee, pppoe and the MPD node rebuilt with IPCP.
        $ids = explode('.', $sample->instance);
        if (count(array_unique($ids)) !== 5 || count($ids) !== 5) {
            return false;
        }
        foreach ($ids as $id) {
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id) || (int)$id > 4294967295) {
                return false;
            }
        }
        return true;
    }

    private static function decode(string $raw): object
    {
        $sample = MappingRequest::decode($raw);
        if (
            !is_int($sample->index ?? null) || $sample->index <= 0
            || !is_int($sample->now ?? null) || $sample->now < 0
            || !is_int($sample->monotonic ?? null) || $sample->monotonic < 0
            || intdiv($sample->monotonic, 1000) !== $sample->now
            || !is_int($sample->observed ?? null) || $sample->observed <= 0
            || !in_array($sample->link ?? null, ['Up', 'Down', 'Unknown'], true)
        ) {
            throw new RuntimeException('Invalid device sample');
        }
        return $sample;
    }

    private static function eligible(
        array $before, array $after, string $family, object $first, object $last, ?bool $ipv6Enabled, array &$deadlines
    ): ?array
    {
        $mode = $before[$family] ?? '';
        $ppp = ($last->carrier ?? null) === 'PPPoE';
        $modes = $ppp ? ['IPv4' => ['pppoe'], 'IPv6' => ['dhcp6', 'slaac', 'pppoev6']]
            : ['IPv4' => ['dhcp'], 'IPv6' => ['dhcp6', 'slaac']];
        if ($mode !== ($after[$family] ?? '') || (($ppp || IpAddress::family($mode) !== $family)
            && !in_array($mode, $modes[$family], true))) {
            return null;
        }
        if ($family === 'IPv6' && $ipv6Enabled !== true) {
            return $ipv6Enabled === false ? [] : null;
        }
        $addresses = self::addresses($last->$family ?? null, $family);
        if ($addresses === null || $addresses !== self::addresses($first->$family ?? null, $family)) {
            return null;
        }
        $eligible = [];
        foreach ($addresses as $address => $record) {
            // A shortened lifetime also limits reuse of a previously eligible address.
            if ($family === 'IPv6' && $record['preferredUntil'] !== -1) {
                $deadlines[$address] = $record['preferredUntil'];
            }
            if ($family === 'IPv6' && (in_array(true, $record['flags'], true)
                || ($record['preferredUntil'] !== -1 && $record['preferredUntil'] <= $last->now)
                || ($record['validUntil'] !== -1 && $record['validUntil'] <= $last->now))) {
                continue;
            }
            $eligible[] = $address;
        }
        return $eligible;
    }

    private static function addresses(mixed $items, string $family): ?array
    {
        if (!is_array($items)) {
            return null;
        }
        $addresses = [];
        foreach ($items as $raw) {
            if (!is_string($raw->address ?? null) || IpAddress::family($raw->address) !== $family
                || !is_int($raw->prefixLength ?? null) || $raw->prefixLength < 0
                || $raw->prefixLength > ($family === 'IPv4' ? 32 : 128)) {
                return null;
            }
            $address = IpAddress::canonical($raw->address);
            if (isset($addresses[$address])) {
                return null;
            }
            $record = ['prefix' => $raw->prefixLength];
            if ($family === 'IPv6') {
                foreach (['temporary', 'deprecated', 'tentative', 'duplicated', 'detached', 'anycast'] as $flag) {
                    if (!is_bool($raw->flags->$flag ?? null)) {
                        return null;
                    }
                    $record['flags'][$flag] = $raw->flags->$flag;
                }
                foreach (['preferredUntil', 'validUntil'] as $field) {
                    if (!is_int($raw->$field ?? null) || $raw->$field < -1) {
                        return null;
                    }
                    $record[$field] = $raw->$field;
                }
                if ($raw->validUntil !== -1 && ($raw->preferredUntil === -1 || $raw->preferredUntil > $raw->validUntil)) {
                    return null;
                }
            }
            $addresses[$address] = $record;
        }
        ksort($addresses, SORT_STRING);
        return $addresses;
    }
}
