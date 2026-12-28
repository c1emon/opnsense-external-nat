<?php

namespace Clemon\ExternalNat;

use OPNsense\Core\Backend;

final class Snapshot
{
    // Requalify the platform, plugin and combinations together before widening this gate.
    private const FULL_VERSION = null;
    private const VERIFIED_COMBINATIONS = [
        'IPv4/DNAT/TCP/Static', 'IPv4/DNAT/UDP/Static', 'IPv6/DNAT/TCP/Static', 'IPv6/DNAT/UDP/Static',
        'IPv6/Firewall/TCP/Direct', 'IPv6/Firewall/UDP/Direct',
    ];

    public static function local(StateStore $store, bool $console = false): array
    {
        [$state, $pending, $hint, $disabling] = $store->locked(static fn($lock) => [
            $store->operationState(), StateStore::markers($lock), $store->hint->get(), $store->disabling(),
        ]);
        $combinations = StaticProfile::combinations($state['rules']);
        // A firmware qualification can change without a local revision change.
        $sharingKnown = !StaticSharing::blocked($state);
        $data = [
            'revision' => $state['revision'], 'maxMappings' => $state['maxMappings'],
            'maxEndpoints' => $state['maxEndpoints'], 'registerAnchors' => $state['registerAnchors'],
            'interface' => $state['interface'], 'authorized' => $combinations !== [], 'combinations' => $combinations,
            'sharing' => $state['sharing'],
            'usage' => StaticAllocation::usage($state['records']),
            'incidents' => StateStore::publicIncidents($state['incidents'] + ($pending['incidents'] ?? [])),
            'runtimeKnown' => $sharingKnown && isset($hint['pf'], $hint['binding'], $hint['local'], $hint['device'], $hint['runtime']),
            'pending' => (bool)$state['orphans'] || (bool)array_filter($state['records'],
                static fn($row) => $row['withdraw'] || $row['confirming'] || $row['result'] === 'Pending'),
            'policyUnreadable' => !empty($state['policyUnreadable']),
            'saveFailed' => (bool)$pending, 'disabling' => $disabling,
            'emergencyDisabled' => $state['emergencyDisabled'], 'retiring' => $state['retiring'],
            'changeToken' => $sharingKnown && !$pending && !$disabling && empty($state['policyUnreadable'])
                && ($hint['revision'] ?? null) === $state['revision'] ? ($hint['token'] ?? null) : null,
            'inspection' => array_intersect_key($hint, array_flip(['ready', 'checkedAt', 'failure', 'pfUnavailable'])),
            'rollbackId' => $pending['rollback']['rollbackId'] ?? $state['rollbackId'],
        ];
        if ($console) {
            $data['retries'] = array_values(array_map(static fn($row) => ['mappingId' => $row['entry']['mappingId']] + $row['retry'],
                array_filter($state['records'], static fn($row) => isset($row['retry']))));
        }
        $data['verifiedBuild'] = true;
        foreach (['core' => 'platformVersion', 'external-nat' => 'pluginVersion'] as $product => $field) {
            $raw = @file_get_contents('/usr/local/opnsense/version/' . $product);
            $info = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            if (!is_string($info['product_version'] ?? null) || $info['product_version'] === '') {
                throw new \RuntimeException('Missing product version');
            }
            $data[$field] = $info['product_version'];
            $expected = $product === 'core' ? 'opnsense' : 'os-external-nat';
            $data['verifiedBuild'] = $data['verifiedBuild'] && ($info['product_id'] ?? null) === $expected
                && ($info['product_arch'] ?? null) === 'amd64';
        }
        return $data;
    }

    public static function limits(array $data): array
    {
        return [
            'maxMappings' => $data['maxMappings'], 'maxEndpoints' => $data['maxEndpoints'],
            'maxBatch' => 8, 'maxRequestBytes' => MappingRequest::LIMIT,
        ];
    }

    public static function capabilities(array $data): array
    {
        $full = self::FULL_VERSION !== null && ($data['verifiedBuild'] ?? false) === true && $data['platformVersion'] === '26.7'
            && $data['pluginVersion'] === self::FULL_VERSION;
        return [
            'pluginVersion' => $data['pluginVersion'], 'platformVersion' => $data['platformVersion'],
            'compatibility' => $full ? 'Full' : 'Unsupported',
            'profiles' => !$full || !$data['authorized'] || !$data['registerAnchors'] ? []
                : StaticProfile::profiles($data['combinations'], self::VERIFIED_COMBINATIONS,
                    $data['sharing'], VerifiedSharing::PROFILES),
        ];
    }

    public static function status(array $data): array
    {
        $complete = isset($data['emergencyDisabled'], $data['retiring'])
            && empty($data['saveFailed']) && empty($data['disabling']);
        $degraded = !empty($data['policyUnreadable']) || !empty($data['saveFailed']) || !empty($data['incidents'])
            || !empty($data['rollbackId']) || !empty($data['disabling']) || !empty($data['retiring'])
            || !empty($data['emergencyDisabled']) || !empty($data['pending']) || !empty($data['inspection']['failure'])
            || !empty($data['inspection']['pfUnavailable']);
        $ready = !empty($data['changeToken']) && $complete && !empty($data['inspection']['ready']) && !empty($data['runtimeKnown'])
            && !empty($data['registerAnchors']);
        return [
            'changeToken' => $data['changeToken'] ?? null,
            'health' => $degraded ? 'Degraded' : ($ready ? 'Ready' : 'Unknown'),
            'usage' => $data['usage'],
            'protection' => ['complete' => $complete,
                'emergencyDisabled' => $data['emergencyDisabled'] ?? null, 'retiring' => $data['retiring'] ?? null,
                'incidents' => $data['incidents'] ?? []],
        ];
    }

    public static function fetch(): ?array
    {
        try {
            $raw = (new Backend())->configdRun('external-nat snapshot', false, 10);
            $snapshot = MappingRequest::decode($raw);
            if (!is_array($snapshot->sharing ?? null)) {
                return null;
            }
            foreach ($snapshot->sharing as $profile) {
                if (!is_object($profile) || !is_array($profile->multipleExternalEntries ?? null)) {
                    return null;
                }
            }
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            StaticSharing::index($data['sharing']);
        } catch (\Throwable $error) {
            return null;
        }
        if (
            !is_array($data) || array_key_exists('error', $data)
            || !is_string($data['revision'] ?? null)
            || !preg_match('/^(0|[1-9][0-9]*)$/D', $data['revision'])
            || !is_int($data['maxMappings'] ?? null)
            || $data['maxMappings'] < 0
            || !is_int($data['maxEndpoints'] ?? null) || $data['maxEndpoints'] < 0
            || !is_int($data['usage']['mappings'] ?? null) || $data['usage']['mappings'] < 0
            || !is_int($data['usage']['endpoints'] ?? null) || $data['usage']['endpoints'] < 0
            || count($data['usage']) !== 2
            || !is_bool($data['registerAnchors'] ?? null) || !is_bool($data['emergencyDisabled'] ?? null)
            || !is_bool($data['retiring'] ?? null) || !is_bool($data['disabling'] ?? null)
            || !is_bool($data['saveFailed'] ?? null) || !is_bool($data['policyUnreadable'] ?? null)
            || !is_bool($data['pending'] ?? null) || !is_bool($data['runtimeKnown'] ?? null)
            || !is_array($data['incidents'] ?? null) || !array_is_list($data['incidents'])
            || !is_array($data['inspection'] ?? null)
            || !is_string($data['interface'] ?? null) || !is_bool($data['authorized'] ?? null)
            || !is_array($data['combinations'] ?? null) || !array_is_list($data['combinations'])
            || $data['authorized'] !== (bool)$data['combinations']
            || array_filter($data['combinations'], static fn($p) => !in_array($p, StaticProfile::COMBINATIONS, true))
            || !is_string($data['pluginVersion'] ?? null) || $data['pluginVersion'] === ''
            || !is_string($data['platformVersion'] ?? null) || $data['platformVersion'] === ''
        ) {
            return null;
        }
        return $data;
    }
}
