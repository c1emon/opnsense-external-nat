<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use Throwable;

/** Collect device facts and invalidate volatile hints under the current operation lock. */
final class OperationFacts
{
    public static function binding(MappingOperation $run, ?string $observed = null): ?string
    {
        try {
            $device = InterfaceFacts::binding('/conf/config.xml', $run->state['interface'])['device'];
        } catch (Throwable) {
            $device = null;
        }
        try {
            $run->store->stability->checkDevice($device);
        } catch (Throwable) {
            $run->blocked = true;
        }
        self::track($run, 'device', $device === null ? null : [$device]);
        if ($observed !== null && $device !== null && $observed !== $device) {
            DynamicFollow::recordLoss($run, ['device' => $device]);
        }
        return $device;
    }

    /** null denotes incomplete evidence, never absence. */
    public static function available(?array $facts, string $address): ?bool
    {
        $addresses = $facts['addresses'][IpAddress::family($address)] ?? null;
        return $addresses === null ? null : in_array($address, $addresses, true);
    }

    /** A routed VIP is never required on the WAN. Its ingress binding still must be up. */
    public static function entryAvailable(?array $facts, array $entry): ?bool
    {
        if (($entry['addressType'] ?? '') === 'Dynamic') {
            $set = $facts['dynamic'][$entry['family']] ?? null;
            return $set === null ? null : isset($set[$entry['externalAddress']]);
        }
        if ($entry['mode'] === 'Firewall') {
            return match ($facts['link'] ?? null) {
                'Up' => is_bool($facts['ipv6Enabled'] ?? null) ? $facts['ipv6Enabled'] : null,
                'Down' => false,
                default => null,
            };
        }
        return self::available($facts, $entry['externalAddress']);
    }

    /** Collect one fresh interface and local-address sample alongside an explicit PF inspection. */
    public static function allocation(MappingOperation $run, array $pf): array
    {
        return self::interfaceFacts($run) + ['local' => self::localAddresses($run), 'nat' => $pf['nat']];
    }

    public static function opening(MappingOperation $run, array $pf): array
    {
        $facts = self::allocation($run, $pf);
        if (!$run->state['registerAnchors'] || $run->store->snapshot()['revision'] !== $run->state['revision']) {
            throw new RuntimeException('Interface unavailable');
        }
        return $facts;
    }

    /** Discovery remains independent of PF and of the presence of declarations. */
    public static function sampleInterface(MappingOperation $run): void
    {
        try {
            $run->sample = $run->store->stability->poll($run->state, InterfaceFacts::current(...), $observed);
        } catch (Throwable) {
            $run->blocked = $run->blocked || $run->store->stability->blocked();
            self::track($run, 'interfaces', null);
            syslog(LOG_ERR, 'External NAT dynamic discovery incomplete');
        }
        if ($observed !== null) {
            try {
                DynamicFollow::recordLoss($run, $observed);
            } catch (Throwable $error) {
                // A worker can still shrink under this lock when the journal is unavailable.
                MappingWithdrawal::withdraw($run, save: false);
                throw $error;
            }
        }
    }

    public static function interfaceFacts(MappingOperation $run, bool $withdrawing = false, ?array &$observed = null): array
    {
        $items = $facts = null;
        try {
            $facts = $run->store->stability->observe($run->state, InterfaceFacts::current(...), $observed);
            $items = InterfaceQuery::discover($run->state, static fn() => $facts)['interfaces'];
            $items = InterfaceQuery::sample($items);
            return $facts;
        } finally {
            $run->blocked = $run->blocked || $run->store->stability->blocked();
            if (!$withdrawing && $observed !== null) {
                DynamicFollow::recordLoss($run, $observed);
            }
            self::track($run, 'device', $facts ? [$facts['device']] : null);
            self::track($run, 'interfaces', $items);
            self::track($run, 'binding', $facts === null ? null : self::bindingSample($facts));
        }
    }

    /** Hints reflect whether each family is trusted, not which runtime session supplied the sample. */
    public static function bindingSample(array $facts): array
    {
        unset($facts['observedAt'], $facts['local'], $facts['monotonic'], $facts['deadlines']);
        if (isset($facts['instances'])) {
            $facts['instances'] = array_map(static fn($instance) => $instance !== null, $facts['instances']);
        }
        return $facts;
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
