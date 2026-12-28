<?php

namespace Clemon\ExternalNat;

/** Product metadata can change independently of the SQLite revision. */
final class DeviceCapabilities
{
    public static function build(): array
    {
        $data = ['verifiedBuild' => true];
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

    public static function full(array $build): bool
    {
        return VerifiedBuild::FULL_VERSION !== null && ($build['verifiedBuild'] ?? false) === true
            && $build['platformVersion'] === '26.7' && $build['pluginVersion'] === VerifiedBuild::FULL_VERSION;
    }

    /** Use the same exact profile selection for discovery and autonomous sharing. */
    public static function profiles(array $build, bool $registered, array $enabled, array $sharing): array
    {
        return !$registered || !self::full($build) ? [] : StaticProfile::profiles(
            $enabled, VerifiedBuild::COMBINATIONS, $sharing, VerifiedBuild::PROFILES
        );
    }
}
