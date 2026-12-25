<?php

namespace Clemon\ExternalNat;

use InvalidArgumentException;

final class StaticPolicy
{
    private const PROFILE = [
        'families' => 'IPv4', 'modes' => 'DNAT', 'protocols' => 'TCP', 'addressTypes' => 'Static',
    ];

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
            foreach (self::PROFILE as $field => $value) {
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
                        'addressCategories' => in_array($value, ['Private', 'Shared', 'GlobalUnicast'], true),
                        'externalCIDRs', 'targetCIDRs' => self::cidr($value),
                        'externalPorts', 'targetPorts' => $values === ['*'] || self::port($value),
                        default => (self::PROFILE[$field] ?? null) === $value,
                    }, 'rule value');
                }
            }
        }
        return $data;
    }

    private static function cidr(string $value): bool
    {
        return preg_match('~^([0-9.]+)/(0|[1-9]|[12][0-9]|3[0-2])$~D', $value, $m)
            && filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
    }

    private static function port(string $value): bool
    {
        return preg_match('/^([1-9][0-9]{0,4})(?:-([1-9][0-9]{0,4}))?$/D', $value, $m)
            && $m[1] <= ($m[2] ?? 65535) && ($m[2] ?? $m[1]) <= 65535;
    }

    private static function contains(array $ranges, string $ip): bool
    {
        foreach ($ranges as $range) {
            [$network, $bits] = explode('/', $range);
            if (((ip2long($network) ^ ip2long($ip)) >> (32 - (int)$bits)) === 0) {
                return true;
            }
        }
        return false;
    }

    public static function category(string $ip): ?string
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return null;
        }
        return match (true) {
            self::contains(['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'], $ip) => 'Private',
            self::contains(['100.64.0.0/10'], $ip) => 'Shared',
            self::contains(['0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24',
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
        return $rule['enabled'] && in_array(self::category($ip), $rule['addressCategories'], true)
            && (!isset($rule['externalCIDRs']) || self::contains($rule['externalCIDRs'], $ip));
    }

    public static function invalid(object $item): ?string
    {
        $family = $item->family === 'IPv4' ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;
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
            || !filter_var($item->targetAddress, FILTER_VALIDATE_IP, $family)
            || ($item->addressType !== 'Dynamic' && !filter_var($item->externalAddress, FILTER_VALIDATE_IP, $family))) {
            return 'InvalidEntry';
        }
        if ($item->family !== 'IPv4' || $item->mode !== 'DNAT' || $item->protocol !== 'TCP'
            || $item->addressType !== 'Static') {
            return 'UnsupportedProfile';
        }
        return $item->externalAddress !== $item->targetAddress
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
                    && self::matchesPort($rule['externalPorts'], $item->externalPort)
                    && (!isset($rule['targetCIDRs']) || self::contains($rule['targetCIDRs'], $item->targetAddress))
                    && self::matchesPort($rule['targetPorts'] ?? ['*'], $item->targetPort)) {
                    return null;
                }
            }
        }
        return 'LocalDenied';
    }
}
