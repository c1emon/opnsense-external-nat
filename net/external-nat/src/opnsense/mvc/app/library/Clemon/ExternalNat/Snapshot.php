<?php

namespace Clemon\ExternalNat;

use OPNsense\Core\Backend;

final class Snapshot
{
    public static function local(StateStore $store, bool $console = false): array
    {
        [$state, $pending, $hint, $disabling] = $store->locked(static fn($lock) => [
            $store->mappings(true), StateStore::markers($lock), $store->hint->get(), $store->disabling(),
        ]);
        $data = [
            'revision' => $state['revision'], 'maxMappings' => $state['maxMappings'],
            'maxEndpoints' => $state['maxEndpoints'], 'registerAnchors' => $state['registerAnchors'],
            'interface' => $state['interface'], 'authorized' => in_array(true, array_column($state['rules'], 'enabled'), true),
            'usage' => StaticAllocation::usage($state['records']),
            'incidents' => StateStore::publicIncidents($state['incidents'] + ($pending['incidents'] ?? [])),
            'policyUnreadable' => !empty($state['policyUnreadable']),
            'saveFailed' => (bool)$pending, 'disabling' => $disabling,
            'emergencyDisabled' => $state['emergencyDisabled'], 'retiring' => $state['retiring'],
            'changeToken' => !$pending && !$disabling && empty($state['policyUnreadable'])
                && ($hint['revision'] ?? null) === $state['revision'] ? ($hint['token'] ?? null) : null,
            'inspection' => array_intersect_key($hint, array_flip(['ready', 'checkedAt', 'failure'])),
            'rollbackId' => $pending['rollback']['rollbackId'] ?? $state['rollbackId'],
        ];
        if ($console) {
            $data['retries'] = array_values(array_map(static fn($row) => ['mappingId' => $row['entry']['mappingId']] + $row['retry'],
                array_filter($state['records'], static fn($row) => isset($row['retry']))));
        }
        foreach (['core' => 'platformVersion', 'external-nat' => 'pluginVersion'] as $product => $field) {
            $raw = @file_get_contents('/usr/local/opnsense/version/' . $product);
            $info = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            if (!is_string($info['product_version'] ?? null) || $info['product_version'] === '') {
                throw new \RuntimeException('Missing product version');
            }
            $data[$field] = $info['product_version'];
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
        return [
            'pluginVersion' => $data['pluginVersion'], 'platformVersion' => $data['platformVersion'],
            'compatibility' => 'Unsupported',
            'profiles' => !$data['authorized'] ? [] : [[
                'family' => 'IPv4', 'mode' => 'DNAT', 'protocol' => 'TCP',
                'addressType' => 'Static', 'multipleExternalEntries' => [],
            ]],
        ];
    }

    public static function status(array $data): array
    {
        return [
            'changeToken' => $data['changeToken'] ?? null, 'health' => !empty($data['policyUnreadable']) || !empty($data['saveFailed']) || !empty($data['incidents'])
                || !empty($data['rollbackId']) || !empty($data['disabling']) || !empty($data['retiring'])
                || !empty($data['emergencyDisabled']) ? 'Degraded' : 'Unknown',
            'usage' => $data['usage'],
            'protection' => ['complete' => isset($data['emergencyDisabled'], $data['retiring'])
                && empty($data['saveFailed']) && empty($data['disabling']),
                'emergencyDisabled' => $data['emergencyDisabled'] ?? null, 'retiring' => $data['retiring'] ?? null,
                'incidents' => $data['incidents'] ?? []],
        ];
    }

    public static function fetch(): ?array
    {
        try {
            $raw = (new Backend())->configdRun('external-nat snapshot', false, 10);
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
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
            || !is_bool($data['registerAnchors'] ?? null)
            || !is_string($data['interface'] ?? null) || !is_bool($data['authorized'] ?? null)
            || !is_string($data['pluginVersion'] ?? null) || $data['pluginVersion'] === ''
            || !is_string($data['platformVersion'] ?? null) || $data['platformVersion'] === ''
        ) {
            return null;
        }
        return $data;
    }
}
