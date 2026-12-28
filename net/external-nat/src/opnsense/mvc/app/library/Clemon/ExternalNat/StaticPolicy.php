<?php

namespace Clemon\ExternalNat;

use InvalidArgumentException;

final class StaticPolicy
{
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
        self::require(is_array($config['rules'] ?? null), 'rules');
        foreach ($config['rules'] as &$rule) {
            self::require(is_object($rule), 'rule');
            $rule = (array)$rule;
        }
        return self::config($config);
    }

    public static function config(array $data): array
    {
        self::require(count($data) === 5 && is_string($data['revision'] ?? null)
            && preg_match('/^(0|[1-9][0-9]*)$/D', $data['revision']), 'configuration or revision');
        self::require(is_string($data['interface'] ?? null)
            && preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/D', $data['interface']), 'interface');
        foreach (['maxMappings', 'maxEndpoints'] as $field) {
            self::require(is_int($data[$field] ?? null) && $data[$field] >= 0, $field);
        }
        self::require(is_array($data['rules'] ?? null) && array_is_list($data['rules']), 'rules');
        $names = [];
        foreach ($data['rules'] as &$rule) {
            $name = $rule['name'] ?? null;
            self::require(is_string($name) && trim($name) !== '' && !isset($names[$name]), 'rule name');
            $names[$name] = true;
            $rule += ['enabled' => true, 'addressCategories' => ['GlobalUnicast']];
            self::require(is_bool($rule['enabled']), 'enabled');
            foreach (StaticProfile::RULE_FIELDS as $field => $value) {
                self::require(isset($rule[$field]), $field);
            }
            self::require(isset($rule['externalPorts']), 'externalPorts');
            foreach ($rule as $field => $values) {
                if ($field === 'name' || $field === 'enabled') {
                    continue;
                }
                self::require(is_array($values) && array_is_list($values) && $values, 'rule field');
                foreach ($values as $value) {
                    self::require(is_string($value) && match ($field) {
                        'addressCategories' => in_array($value, ['Private', 'Shared', 'GlobalUnicast', 'ULA'], true),
                        'externalCIDRs', 'targetCIDRs' => IpAddress::cidr($value),
                        'externalPorts', 'targetPorts' => $values === ['*'] || self::port($value),
                        default => in_array($value, StaticProfile::RULE_FIELDS[$field] ?? [], true),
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
        $family = IpAddress::family($ip);
        if ($family === null) {
            return null;
        }
        if ($family === 'IPv6') {
            return match (true) {
                IpAddress::contains(['fc00::/7'], $ip) => 'ULA',
                // Exclude special-use, documentation and transition ranges from static grants.
                IpAddress::contains(['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'], $ip) => null,
                IpAddress::contains(['2000::/3'], $ip) => 'GlobalUnicast',
                default => null,
            };
        }
        return match (true) {
            IpAddress::contains(['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'], $ip) => 'Private',
            IpAddress::contains(['100.64.0.0/10'], $ip) => 'Shared',
            IpAddress::contains(['0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24',
                '192.0.2.0/24', '192.88.99.0/24', '198.18.0.0/15', '198.51.100.0/24',
                '203.0.113.0/24', '224.0.0.0/3'], $ip) => null,
            default => 'GlobalUnicast',
        };
    }

    private static function matchesPort(array $ports, int $port): bool
    {
        foreach ($ports as $range) {
            $bounds = explode('-', $range);
            if ($range === '*' || ($port >= $bounds[0] && $port <= ($bounds[1] ?? $bounds[0]))) {
                return true;
            }
        }
        return false;
    }

    public static function allowsAddress(array $rule, string $ip): bool
    {
        return StaticProfile::enabled($rule) && in_array(IpAddress::family($ip), $rule['families'], true)
            && in_array(self::category($ip), $rule['addressCategories'], true)
            && (!isset($rule['externalCIDRs']) || IpAddress::contains($rule['externalCIDRs'], $ip));
    }

    public static function invalid(object $item): ?string
    {
        if ($item->interface === '' || !in_array($item->family, ['IPv4', 'IPv6'], true)
            || !in_array($item->mode, ['DNAT', 'Firewall'], true)
            || !in_array($item->protocol, ['TCP', 'UDP'], true)
            || !in_array($item->addressType, ['Static', 'Dynamic', 'Direct'], true)
            || ($item->mode === 'Firewall') !== ($item->addressType === 'Direct')
            || ($item->mode === 'Firewall' && ($item->family !== 'IPv6'
                || $item->externalPort !== $item->targetPort
                || @inet_pton($item->externalAddress) !== @inet_pton($item->targetAddress)))
            || $item->externalPort < 1 || $item->externalPort > 65535
            || $item->targetPort < 1 || $item->targetPort > 65535
            || IpAddress::family($item->targetAddress) !== $item->family
            || ($item->addressType !== 'Dynamic' && IpAddress::family($item->externalAddress) !== $item->family)) {
            return 'InvalidEntry';
        }
        if (!StaticProfile::supports((array)$item)) {
            return 'UnsupportedProfile';
        }
        return IpAddress::canonical($item->externalAddress) !== IpAddress::canonical($item->targetAddress)
            && self::category($item->externalAddress) && self::category($item->targetAddress) ? null : 'InvalidEntry';
    }

    public static function denial(object $item, array $state): ?string
    {
        if ($reason = self::invalid($item)) {
            return $reason;
        }
        if ($item->interface === $state['interface']) {
            foreach ($state['rules'] as $rule) {
                if (self::allowsAddress($rule, $item->externalAddress)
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
