<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** v10 retains one current responsibility per actual address, including during withdrawal. */
final class MappingDeclaration
{
    private const HEADER = ['entry' => null, 'baseRevision' => null, 'mappingVersion' => null,
        'phase' => null, 'reason' => null];
    private const STATUS = ['withdraw' => false, 'deviations' => [], 'confirming' => false];

    /** Convert the validated flat representation used by the static executor. */
    public static function fromStatic(string $key, array $row, array $state): array
    {
        MappingRecord::validateStatic($key, $row, $state);
        $declaration = array_intersect_key($row, self::HEADER);
        $evidence = array_diff_key($row, self::HEADER);
        if ($row['endpointVersion'] === null) {
            // Cleanup can mark even an unattempted declaration for withdrawal.
            if ($row['withdraw']) {
                $declaration['withdraw'] = true;
            }
            if (isset($row['retry'])) {
                $declaration['retry'] = $row['retry'];
            }
        }
        $declaration['attempts'] = $row['endpointVersion'] === null
            ? [] : [['address' => $row['entry']['externalAddress']] + $evidence];
        return $declaration;
    }

    /** Project a validated MappingStorage row only onto the executor that can represent it. */
    public static function toStatic(array $declaration): array
    {
        if (!in_array($declaration['entry']['addressType'], ['Static', 'Direct'], true)
            || count($declaration['attempts']) > 1) {
            throw new RuntimeException('Dynamic declaration requires per-address execution');
        }
        $evidence = $declaration['attempts'][0] ?? $declaration;
        $row = self::HEADER + self::STATUS + array_intersect_key($evidence, ['retry' => null]) + MappingRecord::ATTEMPT;
        return array_replace($row, array_intersect_key($declaration + $evidence, $row));
    }

    private static function validBinding(mixed $pair, mixed $device = null): bool
    {
        return is_array($pair) && array_is_list($pair) && count($pair) === 2
            && is_string($pair[0]) && $pair[0] !== '' && is_string($pair[1])
            && preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{0,14}$/D', $pair[1])
            && ($device === null || $pair[1] === $device);
    }

    private static function validDynamicEntry(array $entry): bool
    {
        return MappingEntry::valid((object)$entry)
            && IpAddress::canonical($entry['targetAddress']) === $entry['targetAddress']
            && IpAddress::category($entry['targetAddress']) !== null;
    }

    private static function validAddress(array $entry, string $address): bool
    {
        if ($entry['addressType'] !== 'Dynamic') {
            return $address === $entry['externalAddress'];
        }
        $category = IpAddress::category($address);
        return $category !== null && IpAddress::canonical($address) === $address
            && IpAddress::family($address) === $entry['family'] && $address !== $entry['targetAddress']
            && ($entry['family'] !== 'IPv6' || $category === 'GlobalUnicast');
    }

    public static function validate(string $key, array $declaration, array $state): void
    {
        MappingRecord::validateHeader($key, $declaration, $state);
        $entry = $declaration['entry'];
        $dynamic = ($entry['addressType'] ?? null) === 'Dynamic';
        $attempts = $declaration['attempts'] ?? null;
        if (!is_array($attempts) || !array_is_list($attempts)
            || ($dynamic ? !self::validDynamicEntry($entry) : !MappingEntry::validConcrete($entry))
            || (count($attempts) > 1 && (!$dynamic || $entry['family'] !== 'IPv6'))) {
            throw new RuntimeException('Invalid mapping declaration');
        }
        $extra = array_diff_key($declaration, self::HEADER + ['attempts' => null]);
        if ($dynamic && array_key_exists('reset', $extra)) {
            $reset = $extra['reset'];
            if ($entry['family'] !== 'IPv4' || ($reset !== true && (!is_array($reset) || count($reset) !== 3
                || !is_string($reset['address'] ?? null) || !self::validAddress($entry, $reset['address'])
                || !is_int($reset['since'] ?? null) || $reset['since'] < 0
                || !self::validBinding($reset['binding'] ?? null)))) {
                throw new RuntimeException('Invalid stability reset');
            }
            unset($extra['reset']);
        }
        if ($extra) {
            if ($dynamic || $attempts || array_diff_key($extra, ['withdraw' => null, 'retry' => null])
                || (array_key_exists('withdraw', $extra) && $extra['withdraw'] !== true)) {
                throw new RuntimeException('Unexpected declaration evidence');
            }
            $empty = $extra + self::STATUS + MappingRecord::ATTEMPT;
            MappingRecord::validateEvidence($empty, $declaration['mappingVersion'], $state);
        }
        $seen = [];
        foreach ($attempts as $attempt) {
            if (!is_array($attempt) || !is_string($address = $attempt['address'] ?? null) || isset($seen[$address])
                || !isset($attempt['endpointVersion'])
                || array_diff_key($attempt, self::STATUS + MappingRecord::ATTEMPT
                    + ['address' => null, 'retry' => null] + ($dynamic ? ['binding' => null, 'exiting' => null] : []))
                || ($dynamic && !self::validBinding($attempt['binding'] ?? null, $attempt['device'] ?? null))
                || (array_key_exists('exiting', $attempt) && ($attempt['exiting'] !== true || !$attempt['withdraw']))
                || !self::validAddress($entry, $address)) {
                throw new RuntimeException('Invalid actual address or attempt');
            }
            MappingRecord::validateEvidence($attempt, $declaration['mappingVersion'], $state);
            $seen[$address] = true;
        }
    }
}
