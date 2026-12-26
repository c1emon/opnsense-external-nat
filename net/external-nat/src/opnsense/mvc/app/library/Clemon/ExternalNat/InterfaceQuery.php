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

    /** Filter before handing data to configd. No device or kernel details cross this boundary. */
    public static function discover(array $state, callable $collect): array
    {
        $result = ['revision' => $state['revision'], 'interfaces' => []];
        if (!StaticProfile::authorized($state['rules'])) {
            return $result;
        }
        $item = ['interface' => $state['interface'], 'family' => StaticProfile::CAPABILITY['family']];
        try {
            $facts = $collect($state['interface']);
            $addresses = [];
            foreach ($facts['addresses'] as $ip) {
                foreach ($state['rules'] as $rule) {
                    if (StaticPolicy::allowsAddress($rule, $ip)) {
                        $addresses[] = ['address' => $ip, 'category' => StaticPolicy::category($ip), 'state' => 'Available'];
                        break;
                    }
                }
            }
            $reason = $facts['link'] === 'Down' ? 'LinkDown' : ($facts['addresses'] ? 'NoEligibleAddress' : 'NoAddress');
            $item += ['state' => $addresses ? 'Ready' : 'NotReady', 'addresses' => $addresses,
                'observedAt' => $facts['observedAt'], 'reasons' => $addresses ? [] : [$reason]];
        } catch (\OutOfBoundsException) {
            return $result;
        } catch (\Throwable) {
            $item += ['state' => 'Unknown', 'addresses' => [], 'observedAt' => gmdate('c'), 'reasons' => ['ObservationFailed']];
        }
        $result['interfaces'][] = $item;
        return $result;
    }

    public static function response(string $raw, array $queries): array
    {
        $data = json_decode($raw, false, 10, JSON_THROW_ON_ERROR);
        if (!is_string($data->revision ?? null) || !preg_match('/^(0|[1-9][0-9]*)$/D', $data->revision)
            || !is_array($data->interfaces ?? null) || count($data->interfaces) > 1 || count((array)$data) !== 2) {
            throw new InvalidArgumentException();
        }
        $result = ['revision' => $data->revision];
        foreach ($data->interfaces as $item) {
            if (!is_string($item->interface ?? null) || $item->interface === '' || ($item->family ?? null) !== StaticProfile::CAPABILITY['family']
                || count((array)$item) !== 6 || !is_array($item->addresses ?? null)
                || !is_string($item->observedAt ?? null)
                || !($time = \DateTimeImmutable::createFromFormat(DATE_ATOM, $item->observedAt))
                || $time->format(DATE_ATOM) !== $item->observedAt || !is_array($item->reasons ?? null)
                || !match ($item->state ?? null) {
                    'Ready' => $item->addresses && !$item->reasons,
                    'NotReady' => !$item->addresses && in_array($item->reasons, [['LinkDown'], ['NoEligibleAddress'], ['NoAddress']], true),
                    'Unknown' => !$item->addresses && $item->reasons === ['ObservationFailed'],
                    default => false,
                }) {
                throw new InvalidArgumentException();
            }
            foreach ($item->addresses as $address) {
                if (!is_string($address->address ?? null) || count((array)$address) !== 3
                    || ($address->state ?? null) !== 'Available' || !isset($address->category)
                    || StaticPolicy::category($address->address) !== $address->category) {
                    throw new InvalidArgumentException();
                }
            }
            unset($queries[$item->interface . '/' . $item->family]);
        }
        return $result + ($queries ? ['error' => ['code' => 'LocalDenied']] : ['interfaces' => $data->interfaces]);
    }
}
