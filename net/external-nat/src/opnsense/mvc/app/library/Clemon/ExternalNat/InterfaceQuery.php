<?php

namespace Clemon\ExternalNat;

use InvalidArgumentException;

final class InterfaceQuery
{
    public static function queries(string $raw): array
    {
        $body = MappingRequest::decode($raw);
        if (!(array)$body) {
            return [];
        }
        if (count((array)$body) !== 1 || !is_array($body->queries ?? null)
            || !$body->queries || count($body->queries) > 8) {
            throw new InvalidArgumentException();
        }
        $queries = [];
        foreach ($body->queries as $q) {
            if (!is_object($q) || count((array)$q) !== 2 || !is_string($q->interface ?? null)
                || $q->interface === '' || !in_array($q->family ?? null, ['IPv4', 'IPv6'], true)
                || isset($queries[$q->interface . '/' . $q->family])) {
                throw new InvalidArgumentException();
            }
            $queries[$q->interface . '/' . $q->family] = true;
        }
        return $queries;
    }

    public static function snapshot(StateStore $store): array
    {
        return $store->firewallLocked(static function ($lock, $filter) use ($store) {
            $run = new MappingOperation($store, $lock, [], $filter);
            $run->state = $store->mappings();
            $facts = null;
            $data = self::discover($run->state, static function () use ($run, &$facts) {
                return $run->store->stability->observe($run->state, InterfaceFacts::current(...), $facts);
            });
            if ($facts !== null) {
                DynamicFollow::recordLoss($run, $facts);
            }
            $data['revision'] = $run->state['revision'];
            $store->hint->sample($data['revision'], 'interfaces', self::sample($data['interfaces']));
            return $data;
        }, waitForRead: true);
    }

    /** Filter before handing data to configd. No device or kernel details cross this boundary. */
    public static function discover(array $state, callable $collect): array
    {
        $result = ['revision' => $state['revision'], 'interfaces' => []];
        // Only a DNAT grant authorizes disclosure of addresses held by the interface.
        $families = [];
        foreach ($state['rules'] as $rule) {
            if (StaticProfile::enabled($rule) && in_array('DNAT', $rule['modes'], true)) {
                foreach ($rule['families'] as $family) {
                    foreach ($rule['addressTypes'] as $type) {
                        $families[$family][$type][] = $rule;
                    }
                }
            }
        }
        if (!$families) {
            return $result;
        }
        try {
            $facts = $collect($state['interface']);
        } catch (\OutOfBoundsException) {
            return $result;
        } catch (\Throwable) {
            $facts = null;
        }
        foreach (array_intersect(StaticProfile::FAMILIES, array_keys($families)) as $family) {
            $item = ['interface' => $state['interface'], 'family' => $family,
                'observedAt' => $facts['observedAt'] ?? gmdate('c')];
            $static = isset($families[$family]['Static']) ? ($facts['addresses'][$family] ?? null) : [];
            $dynamic = isset($families[$family]['Dynamic']) ? ($facts['dynamic'][$family] ?? null) : [];
            $addresses = [];
            foreach ($static ?? [] as $ip) {
                foreach ($families[$family]['Static'] as $rule) {
                    if (StaticPolicy::allowsAddress($rule, $ip)) {
                        $addresses[$ip] = ['address' => $ip, 'category' => StaticPolicy::category($ip), 'state' => 'Available'];
                        break;
                    }
                }
            }
            if (!$addresses && ($dynamic === null || ($static === null && !isset($families[$family]['Dynamic'])))) {
                $result['interfaces'][] = $item + ['state' => 'Unknown', 'addresses' => [], 'reasons' => ['ObservationFailed']];
                continue;
            }
            foreach ($dynamic ?? [] as $ip => $status) {
                if (DynamicPolicy::allowsAddress($families[$family]['Dynamic'], $family, $ip)) {
                    $addresses[$ip] ??= ['address' => $ip, 'category' => StaticPolicy::category($ip), 'state' => $status];
                }
            }
            $ready = in_array('Available', array_column($addresses, 'state'), true);
            $held = $static || !empty($facts['dynamicAddresses'][$family]) || !empty($facts['addresses'][$family]);
            $reason = $facts['link'] === 'Down' ? 'LinkDown' : ($held ? 'NoEligibleAddress' : 'NoAddress');
            $result['interfaces'][] = $item + ['state' => $ready ? 'Ready' : 'NotReady',
                'addresses' => array_values($addresses),
                'reasons' => $ready ? [] : [$addresses ? 'AddressStabilizing' : $reason]];
        }
        return $result;
    }

    public static function sample(array $items): array
    {
        foreach ($items as $i => $item) {
            unset($items[$i]['observedAt']);
        }
        return $items;
    }

    public static function response(string $raw, array $queries): array
    {
        $data = MappingRequest::decode($raw);
        if (!is_string($data->revision ?? null) || !preg_match('/^(0|[1-9][0-9]*)$/D', $data->revision)
            || !is_array($data->interfaces ?? null) || count($data->interfaces) > count(StaticProfile::FAMILIES) || count((array)$data) !== 2) {
            throw new InvalidArgumentException();
        }
        $result = ['revision' => $data->revision];
        $byQuery = [];
        $interface = null;
        foreach ($data->interfaces as $item) {
            if (!is_string($item->interface ?? null) || $item->interface === '' || !in_array($item->family ?? null, StaticProfile::FAMILIES, true)
                || count((array)$item) !== 6 || !is_array($item->addresses ?? null)
                || !is_string($item->observedAt ?? null)
                || !($time = \DateTimeImmutable::createFromFormat(DATE_ATOM, $item->observedAt))
                || $time->format(DATE_ATOM) !== $item->observedAt || !is_array($item->reasons ?? null)
                || !match ($item->state ?? null) {
                    'Ready' => in_array('Available', array_column($item->addresses, 'state'), true) && !$item->reasons,
                    'NotReady' => $item->addresses
                        ? $item->reasons === ['AddressStabilizing'] && !in_array('Available', array_column($item->addresses, 'state'), true)
                        : in_array($item->reasons, [['LinkDown'], ['NoEligibleAddress'], ['NoAddress']], true),
                    'Unknown' => !$item->addresses && $item->reasons === ['ObservationFailed'],
                    default => false,
                }) {
                throw new InvalidArgumentException();
            }
            $interface ??= $item->interface;
            $key = $item->interface . '/' . $item->family;
            if ($interface !== $item->interface || isset($byQuery[$key])) {
                throw new InvalidArgumentException();
            }
            $seen = [];
            foreach ($item->addresses as $address) {
                if (!is_string($address->address ?? null) || count((array)$address) !== 3
                    || !in_array($address->state ?? null, ['Available', 'Stabilizing'], true) || !isset($address->category)
                    || ($address->state === 'Stabilizing' && $address->category === 'ULA')
                    || IpAddress::family($address->address) !== $item->family
                    || IpAddress::canonical($address->address) !== $address->address || isset($seen[$address->address])
                    || StaticPolicy::category($address->address) !== $address->category) {
                    throw new InvalidArgumentException();
                }
                $seen[$address->address] = true;
            }
            $byQuery[$key] = $item;
        }
        if (array_diff_key($queries, $byQuery)) {
            return $result + ['error' => ['code' => 'LocalDenied']];
        }
        return $result + ['interfaces' => array_values($queries ? array_intersect_key($byQuery, $queries) : $byQuery)];
    }
}
