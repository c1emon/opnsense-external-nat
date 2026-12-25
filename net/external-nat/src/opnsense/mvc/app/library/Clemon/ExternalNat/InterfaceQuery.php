<?php

namespace Clemon\ExternalNat;

use InvalidArgumentException;

final class InterfaceQuery
{
    /** Preserve JSON objects vs lists across the privileged configd boundary. */
    public static function response(string $raw, array $families): array
    {
        $data = json_decode($raw, false, 12, JSON_THROW_ON_ERROR);
        if (!is_string($data->revision ?? null) || !preg_match('/^(0|[1-9][0-9]*)$/D', $data->revision)) {
            throw new InvalidArgumentException();
        }
        if (property_exists($data, 'error')) {
            if ($data->error !== 'LocalDenied' || count((array)$data) !== 2) {
                throw new InvalidArgumentException();
            }
            return ['revision' => $data->revision, 'error' => ['code' => 'LocalDenied']];
        }
        $items = [];
        foreach ($families as $family) {
            $item = $data->$family ?? null;
            if (
                ($item->interface ?? null) !== 'wan' || ($item->family ?? null) !== $family
                || count((array)$item) !== 9 || !property_exists($item, 'device')
                || ($item->device !== null && (!is_string($item->device)
                    || !preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{0,14}$/D', $item->device)))
                || !in_array($item->link ?? null, ['Up', 'Down', 'Unknown'], true)
                || !in_array($item->readiness ?? null, ['Ready', 'NotReady', 'Unknown'], true)
                || !is_bool($item->complete ?? null) || !is_array($item->addresses ?? null)
                || ($item->device === null && $item->addresses)
                // In this static preview, Ready requires the configured address to be present.
                || ($item->complete && ($item->device === null || $item->link !== 'Up'
                    || $item->readiness !== 'Ready' || !$item->addresses))
                || ($item->reasons ?? null) !== ($item->complete ? [] : ['EvidenceIncomplete'])
                || !is_string($item->observedAt ?? null)
                || !($time = \DateTimeImmutable::createFromFormat(DATE_ATOM, $item->observedAt))
                || $time->format(DATE_ATOM) !== $item->observedAt
            ) {
                throw new InvalidArgumentException();
            }
            foreach ($item->addresses as $address) {
                self::validateAddress($address, $family === 'IPv6', $item->complete);
            }
            $addresses = [];
            foreach ($item->addresses as $address) {
                if ($item->complete && $family === 'IPv4' && in_array($address->address, $data->allowed, true)) {
                    $addresses[] = ['address' => $address->address, 'category' => StaticPolicy::category($address->address), 'state' => 'Available'];
                }
            }
            $state = !$item->complete ? 'Unknown' : ($addresses ? 'Ready' : 'NotReady');
            $items[] = [
                'interface' => 'wan', 'family' => $family, 'state' => $state, 'addresses' => $addresses,
                'observedAt' => $item->observedAt,
                'reasons' => $addresses ? [] : [$item->complete ? 'NoEligibleAddress' : 'ObservationFailed'],
            ];
        }
        return ['revision' => $data->revision, 'interfaces' => $items];
    }

    private static function validateAddress(mixed $item, bool $v6, bool $complete): void
    {
        if (
            !is_string($item->address ?? null) || count((array)$item) !== ($v6 ? 5 : 2)
            || !filter_var($item->address, FILTER_VALIDATE_IP, $v6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4)
            || !is_int($item->prefixLength ?? null) || $item->prefixLength < 0 || $item->prefixLength > ($v6 ? 128 : 32)
        ) {
            throw new InvalidArgumentException();
        }
        if (!$v6) {
            return;
        }
        if (!is_object($item->flags ?? null) || count((array)$item->flags) !== 6) {
            throw new InvalidArgumentException();
        }
        foreach (['temporary', 'deprecated', 'tentative', 'duplicated', 'detached', 'anycast'] as $flag) {
            if (!property_exists($item->flags, $flag)
                || (!is_bool($item->flags->$flag) && ($complete || $item->flags->$flag !== null))) {
                throw new InvalidArgumentException();
            }
        }
        foreach (['preferredLifetime', 'validLifetime'] as $key) {
            $life = $item->$key ?? null;
            if (!is_object($life) || count((array)$life) !== 2 || !property_exists($life, 'seconds')
                || !match ($life->kind ?? null) {
                    'Finite' => is_int($life->seconds) && $life->seconds > 0,
                    'Expired' => $life->seconds === 0,
                    'Infinite' => $life->seconds === null,
                    'Unknown' => !$complete && $life->seconds === null,
                    default => false,
                }) {
                throw new InvalidArgumentException();
            }
        }
    }

    /** Only this preview grammar: all accepted string values are colon-free. */
    public static function families(string $raw): array
    {
        $body = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
        if (is_object($body) && !(array)$body) {
            return ['IPv4'];
        }
        if (
            !is_object($body) || count((array)$body) !== 1
            || !is_array($body->queries ?? null) || !$body->queries || count($body->queries) > 8
            // json_decode collapses duplicate keys. Each extra key requires another
            // literal colon, including escaped spellings of a duplicate name.
            || substr_count($raw, ':') !== 1 + 2 * count($body->queries)
        ) {
            throw new InvalidArgumentException();
        }
        $families = [];
        $denied = false;
        foreach ($body->queries as $query) {
            if (
                !is_object($query) || count((array)$query) !== 2 || !is_string($query->interface ?? null)
                || !in_array($query->family ?? null, ['IPv4', 'IPv6'], true)
                || isset($families[$query->interface . '/' . $query->family])
            ) {
                throw new InvalidArgumentException();
            }
            $denied = $denied || $query->family !== 'IPv4' || $query->interface !== 'wan';
            $families[$query->interface . '/' . $query->family] = $query->family;
        }
        return $denied ? [] : array_values($families);
    }
}
