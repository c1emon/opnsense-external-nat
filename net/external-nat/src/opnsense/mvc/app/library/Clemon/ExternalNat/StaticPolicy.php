<?php

namespace Clemon\ExternalNat;

use InvalidArgumentException;

final class StaticPolicy
{
    public const MAX_STABILITY_SECONDS = 86400;
    public const MAX_INSPECTION_MINUTES = 1440;

    public static function validateTiming(array $data): void
    {
        foreach (['stabilitySeconds' => self::MAX_STABILITY_SECONDS, 'inspectionMinutes' => self::MAX_INSPECTION_MINUTES] as $field => $limit) {
            self::require(is_int($data[$field] ?? null) && $data[$field] >= 1 && $data[$field] <= $limit, $field);
        }
    }

    private static function require(bool $valid, string $field): void
    {
        if (!$valid) {
            throw new InvalidArgumentException("Invalid $field");
        }
    }

    public static function parse(string $raw): array
    {
        return self::decoded((array)MappingRequest::decode($raw));
    }

    public static function decoded(array $config): array
    {
        $config += ['sharing' => []];
        self::require(is_array($config['sharing']), 'sharing');
        foreach ($config['sharing'] as &$profile) {
            self::require(is_object($profile), 'sharing profile');
            $profile = (array)$profile;
        }
        self::require(is_array($config['rules'] ?? null), 'rules');
        foreach ($config['rules'] as &$rule) {
            self::require(is_object($rule), 'rule');
            $rule = (array)$rule;
        }
        return self::config($config);
    }

    public static function config(array $data): array
    {
        $data += ['sharing' => [], 'stabilitySeconds' => 60, 'inspectionMinutes' => 1];
        self::validateTiming($data);
        self::require(count($data) === 8 && is_string($data['revision'] ?? null)
            && preg_match('/^(0|[1-9][0-9]*)$/D', $data['revision']), 'configuration or revision');
        self::require(is_string($data['interface'] ?? null)
            && preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/D', $data['interface']), 'interface');
        foreach (['maxMappings', 'maxEndpoints'] as $field) {
            self::require(is_int($data[$field] ?? null) && $data[$field] >= 0, $field);
        }
        StaticSharing::index($data['sharing']);
        self::require(is_array($data['rules'] ?? null) && array_is_list($data['rules']), 'rules');
        $names = [];
        foreach ($data['rules'] as &$rule) {
            $name = $rule['name'] ?? null;
            self::require(is_string($name) && trim($name) !== '' && !isset($names[$name]), 'rule name');
            $names[$name] = true;
            $rule += ['enabled' => true, 'addressCategories' => ['GlobalUnicast']];
            self::require(is_bool($rule['enabled']), 'enabled');
            self::require((bool)StaticProfile::ruleKeys($rule), 'profile combination');
            self::require(isset($rule['externalPorts']), 'externalPorts');
            foreach ($rule as $field => $values) {
                if ($field === 'name' || $field === 'enabled' || isset(StaticProfile::RULE_FIELDS[$field])) {
                    continue;
                }
                self::require(is_array($values) && array_is_list($values) && $values, 'rule field');
                foreach ($values as $value) {
                    self::require(is_string($value) && match ($field) {
                        'addressCategories' => in_array($value, ['Private', 'Shared', 'GlobalUnicast', 'ULA'], true),
                        'externalCIDRs', 'targetCIDRs' => IpAddress::cidr($value),
                        'externalPorts', 'targetPorts' => $values === ['*'] || self::port($value),
                        default => false,
                    }, 'rule value');
                }
            }
            foreach (array_merge($rule['externalCIDRs'] ?? [], $rule['targetCIDRs'] ?? []) as $range) {
                self::require(in_array(IpAddress::family(explode('/', $range)[0]), $rule['families'], true), 'CIDR family');
            }
        }
        return $data;
    }

    private static function port(string $value): bool
    {
        return preg_match('/^([1-9][0-9]{0,4})(?:-([1-9][0-9]{0,4}))?$/D', $value, $m)
            && $m[1] <= ($m[2] ?? 65535) && ($m[2] ?? $m[1]) <= 65535;
    }

    public static function category(string $ip): ?string
    {
        return IpAddress::category($ip);
    }

    public static function matchesPort(array $ports, int $port): bool
    {
        foreach ($ports as $range) {
            $bounds = explode('-', $range);
            if ($range === '*' || ($port >= $bounds[0] && $port <= ($bounds[1] ?? $bounds[0]))) {
                return true;
            }
        }
        return false;
    }

    public static function allowsAddress(array $rule, string $ip, string $mode = 'DNAT'): bool
    {
        return StaticProfile::enabled($rule) && in_array($mode, $rule['modes'], true)
            && in_array(IpAddress::family($ip), $rule['families'], true)
            && in_array(self::category($ip), $rule['addressCategories'], true)
            && ($mode === 'Firewall' ? self::category($ip) === 'GlobalUnicast'
                : !isset($rule['externalCIDRs']) || IpAddress::contains($rule['externalCIDRs'], $ip));
    }

    public static function invalid(object $item): ?string
    {
        if (!MappingEntry::valid($item)) {
            return 'InvalidEntry';
        }
        if ($item->addressType === 'Dynamic' || !StaticProfile::supports((array)$item)) {
            return 'UnsupportedProfile';
        }
        return self::category($item->externalAddress) && self::category($item->targetAddress) ? null : 'InvalidEntry';
    }

    public static function denial(object $item, array $state): ?string
    {
        if (($item->addressType ?? null) === 'Dynamic') {
            $entry = (array)$item;
            $logical = ['externalAddress' => ''] + $entry;
            if (!MappingEntry::valid((object)$logical) || !IpAddress::category($item->targetAddress)) {
                return 'InvalidEntry';
            }
            $grants = DynamicPolicy::grants($state, $logical);
            return $grants && ($item->externalAddress === '' || DynamicPolicy::allows($grants, $logical, $item->externalAddress))
                ? null : 'LocalDenied';
        }
        if ($reason = self::invalid($item)) {
            return $reason;
        }
        if ($item->interface === $state['interface']) {
            foreach ($state['rules'] as $rule) {
                if (self::allowsAddress($rule, $item->externalAddress, $item->mode)
                    && in_array($item->addressType, $rule['addressTypes'], true)
                    && in_array($item->protocol, $rule['protocols'], true)
                    && self::matchesPort($rule['externalPorts'], $item->externalPort)
                    && (!isset($rule['targetCIDRs']) || IpAddress::contains($rule['targetCIDRs'], $item->targetAddress))
                    && self::matchesPort($rule['targetPorts'] ?? ['*'], $item->targetPort)) {
                    return null;
                }
            }
        }
        return 'LocalDenied';
    }
}
