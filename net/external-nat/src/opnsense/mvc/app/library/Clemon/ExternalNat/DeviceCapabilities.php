<?php

namespace Clemon\ExternalNat;

/** Product metadata can change independently of the SQLite revision. */
final class DeviceCapabilities
{
    public const BASELINE_PLATFORM = '26.7';

    private static function validMetadata(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[!-~]+\z/', $value) === 1;
    }

    public static function build(): array
    {
        $data = ['verifiedBuild' => true];
        foreach (['core' => 'platformVersion', 'external-nat' => 'pluginVersion'] as $product => $field) {
            $raw = @file_get_contents('/usr/local/opnsense/version/' . $product);
            // A missing or malformed version file is a device failure, never bad request JSON.
            $info = is_string($raw) ? json_decode($raw, true, 32) : null;
            foreach (['product_version', 'product_id', 'product_arch'] as $key) {
                if (!self::validMetadata($info[$key] ?? null)) {
                    throw new \RuntimeException('Invalid product metadata');
                }
            }
            $data[$field] = $info['product_version'];
            $expected = $product === 'core' ? 'opnsense' : 'os-external-nat';
            $data['verifiedBuild'] = $data['verifiedBuild'] && ($info['product_id'] ?? null) === $expected
                && ($info['product_arch'] ?? null) === 'amd64';
        }
        return $data;
    }

    private static function validBuild(array $build): bool
    {
        return ($build['verifiedBuild'] ?? false) === true
            && self::validMetadata($build['platformVersion'] ?? null)
            && self::validMetadata($build['pluginVersion'] ?? null);
    }

    /** Management only. Test coverage does not grant device capabilities. */
    public static function platformCoverage(array $build): string
    {
        if (!self::validBuild($build)) {
            return 'incompatible';
        }
        return $build['platformVersion'] === self::BASELINE_PLATFORM ? 'baseline' : 'unlisted';
    }

    public static function full(array $build): bool
    {
        return VerifiedBuild::FULL_VERSION !== null && self::validBuild($build)
            && $build['pluginVersion'] === VerifiedBuild::FULL_VERSION;
    }

    /** Use the same exact profile selection for discovery and autonomous sharing. */
    public static function profiles(array $build, bool $registered, array $enabled, array $sharing): array
    {
        return !$registered || !self::full($build) ? [] : StaticProfile::profiles(
            $enabled, VerifiedBuild::COMBINATIONS, $sharing, VerifiedBuild::PROFILES
        );
    }

    public static function dynamic(array $state, array $entry): bool
    {
        try {
            return !empty($state['registerAnchors'])
                && in_array(StaticSharing::key($entry), VerifiedBuild::COMBINATIONS, true)
                && self::full(self::build());
        } catch (\Throwable) {
            return false;
        }
    }

    /** Capture once per decision. A snapshot that already read the build must reuse it. */
    public static function sharing(array $state, ?array $build = null): StaticSharing
    {
        if (empty($state['sharing']) || !VerifiedBuild::PROFILES || !empty($state['policyUnreadable'])) {
            return new StaticSharing();
        }
        try {
            $build ??= self::build();
        } catch (\Throwable) {
            // Unreadable metadata cannot grant sharing or prevent a verified withdrawal.
            return new StaticSharing();
        }
        return new StaticSharing(self::profiles($build, $state['registerAnchors'],
            StaticProfile::combinations($state['rules']), $state['sharing']));
    }
}
