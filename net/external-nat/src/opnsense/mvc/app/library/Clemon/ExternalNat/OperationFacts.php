<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use Throwable;

/** Collect device facts and invalidate volatile hints under the current operation lock. */
final class OperationFacts
{
    public static function binding(MappingOperation $run): ?string
    {
        try {
            $device = InterfaceFacts::binding('/conf/config.xml', $run->state['interface'])['device'];
        } catch (Throwable) {
            $device = null;
        }
        self::track($run, 'device', $device === null ? null : [$device]);
        return $device;
    }

    /** null denotes incomplete evidence, never absence. */
    public static function available(?array $facts, string $address): ?bool
    {
        $addresses = $facts['addresses'][IpAddress::family($address)] ?? null;
        return $addresses === null ? null : in_array($address, $addresses, true);
    }

    /** A reload must retain every live binding. A waiting candidate may bind to the current device. */
    public static function device(MappingOperation $run, array $live, ?string $candidate = null): ?string
    {
        $facts = self::interfaceFacts($run);
        if (!$run->state['registerAnchors'] || $run->store->snapshot()['revision'] !== $run->state['revision']) {
            throw new RuntimeException('Interface unavailable');
        }
        foreach ($live as $row) {
            if ($row['device'] !== $facts['device'] || !self::available($facts, $row['entry']['externalAddress'])) {
                return null;
            }
        }
        if ($candidate !== null && !self::available($facts, $candidate)) {
            return null;
        }
        return $facts['device'];
    }

    public static function interfaceFacts(MappingOperation $run): array
    {
        $items = $facts = null;
        try {
            $facts = InterfaceFacts::current($run->state['interface']);
            $items = InterfaceQuery::discover($run->state, static fn() => $facts)['interfaces'];
            $items = InterfaceQuery::sample($items);
            return $facts;
        } finally {
            self::track($run, 'device', $facts ? [$facts['device']] : null);
            self::track($run, 'interfaces', $items);
            unset($facts['observedAt'], $facts['local']);
            self::track($run, 'binding', $facts);
        }
    }

    public static function localAddresses(MappingOperation $run): array
    {
        $local = null;
        try {
            return $local = RuntimeReader::localAddresses();
        } finally {
            self::track($run, 'local', $local);
        }
    }

    public static function samplePf(MappingOperation $run, bool $cleanup = false): array
    {
        try {
            $pf = StaticAnchor::read($run->state['records'], $cleanup);
        } catch (Throwable $error) {
            $run->outage = $run->outage || $error instanceof PfUnavailable;
            self::trackPf($run, ['reports' => [], 'complete' => false]);
            throw $error;
        }
        $run->outage = $run->outage || !($pf['hooks'] ?? true);
        self::trackPf($run, $pf);
        return $pf;
    }

    private static function trackPf(MappingOperation $run, array $pf): void
    {
        $reports = $pf['reports'];
        foreach ($reports as &$report) {
            unset($report['runtime']['checkedAt']);
        }
        unset($report);
        self::track($run, 'pf', $pf['complete'] && ($pf['hooks'] ?? true) ? $reports : null);
    }

    private static function track(MappingOperation $run, string $part, ?array $data): void
    {
        try {
            $run->store->hint->sample($run->state['revision'], $part, $data, $run->outage);
        } catch (Throwable) {
            syslog(LOG_ERR, 'External NAT observation hint unavailable');
            $run->blocked = true;
        }
    }
}
