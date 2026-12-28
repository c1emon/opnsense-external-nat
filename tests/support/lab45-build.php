<?php
namespace Clemon\ExternalNat;

// Select the expected build before opening guest resources. Never infer it from the response.
function lab45ExpectedBuild(array $args): array
{
    return ['platformVersion' => '26.7'] + match ($args) {
        [] => ['pluginVersion' => '0.6.6', 'compatibility' => 'Full'],
        ['--candidate=0.6.7'] => ['pluginVersion' => '0.6.7', 'compatibility' => 'Unsupported'],
        ['--full=0.6.7'] => ['pluginVersion' => '0.6.7', 'compatibility' => 'Full'],
        ['--candidate=0.7.0'] => ['pluginVersion' => '0.7.0', 'compatibility' => 'Unsupported'],
        ['--full=0.7.0'] => ['pluginVersion' => '0.7.0', 'compatibility' => 'Full'],
        ['--candidate=0.8.0'] => ['pluginVersion' => '0.8.0', 'compatibility' => 'Unsupported'],
        ['--full=0.8.0'] => ['pluginVersion' => '0.8.0', 'compatibility' => 'Full'],
        ['--candidate=0.8.1'] => ['pluginVersion' => '0.8.1', 'compatibility' => 'Unsupported'],
        ['--full=0.8.1'] => ['pluginVersion' => '0.8.1', 'compatibility' => 'Full'],
        ['--full=0.9.0'] => ['pluginVersion' => '0.9.0', 'compatibility' => 'Full'],
        ['--candidate=0.9.0'] => ['pluginVersion' => '0.9.0', 'compatibility' => 'Unsupported'],
        default => throw new \InvalidArgumentException('Usage: php tests/p4/lab45.php [--candidate=0.6.7 | --full=0.6.7 | --candidate=0.7.0 | --full=0.7.0 | --candidate=0.8.0 | --full=0.8.0 | --candidate=0.8.1 | --full=0.8.1 | --candidate=0.9.0 | --full=0.9.0]'),
    };
}

function verifyLab45Build(array $capabilities, array $expected): void
{
    foreach ($expected as $key => $value) {
        verify(($capabilities[$key] ?? null) === $value, "Unexpected $key, expected $value");
    }
}
