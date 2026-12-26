<?php

namespace Clemon\ExternalNat;

/** The only implemented combination. Grammar may recognize more than this execution profile. */
final class StaticProfile
{
    public const CAPABILITY = [
        'family' => 'IPv4', 'mode' => 'DNAT', 'protocol' => 'TCP', 'addressType' => 'Static',
    ];
    public const RULE_FIELDS = [
        'families' => self::CAPABILITY['family'], 'modes' => self::CAPABILITY['mode'],
        'protocols' => self::CAPABILITY['protocol'], 'addressTypes' => self::CAPABILITY['addressType'],
    ];
    public const PF_PROTOCOL = 'tcp';
    public const PF_MATCH = 'inet proto ' . self::PF_PROTOCOL;

    public static function supports(array $entry): bool
    {
        foreach (self::CAPABILITY as $field => $value) {
            if (($entry[$field] ?? null) !== $value) {
                return false;
            }
        }
        return true;
    }

    public static function enabled(array $rule): bool
    {
        if (($rule['enabled'] ?? null) !== true) {
            return false;
        }
        foreach (self::RULE_FIELDS as $field => $value) {
            if (!is_array($rule[$field] ?? null) || !in_array($value, $rule[$field], true)) {
                return false;
            }
        }
        return true;
    }

    public static function authorized(array $rules): bool
    {
        foreach ($rules as $rule) {
            if (self::enabled($rule)) {
                return true;
            }
        }
        return false;
    }
}
