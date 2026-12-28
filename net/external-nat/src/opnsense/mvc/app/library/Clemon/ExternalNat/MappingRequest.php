<?php

namespace Clemon\ExternalNat;

use InvalidArgumentException;

/** Bounded M1.4 grammar. Never pass unchecked HTTP data to a privileged action. */
final class MappingRequest
{
    public const MAINTENANCE = ['disable', 'enable', 'retire', 'cleanup'];
    public const LIMIT = 16384;
    private const FIELDS = ['mappingId', 'family', 'interface', 'mode', 'protocol', 'addressType',
        'externalAddress', 'externalPort', 'targetAddress', 'targetPort'];

    private static function require(bool $ok, string $reason = 'InvalidRequest'): void
    {
        if (!$ok) {
            throw new InvalidArgumentException($reason);
        }
    }

    public static function id(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $id) === 1;
    }

    public static function metadata(array $fields): array
    {
        foreach ($fields as $key => $value) {
            self::require(in_array($key, ['owner', 'description'], true) && is_string($value)
                && strlen($value) <= ($key === 'owner' ? 128 : 256) && preg_match('/\\p{Cc}/u', $value) === 0);
        }
        ksort($fields);
        return $fields;
    }

    private static function members(mixed $node): int
    {
        if (!is_array($node) && !is_object($node)) {
            return 0;
        }
        $count = is_object($node) ? count((array)$node) : 0;
        foreach ($node as $child) {
            $count += self::members($child);
        }
        return $count;
    }

    public static function decode(string $raw): object
    {
        $body = self::uniqueKeys($raw);
        self::require(is_object($body));
        return $body;
    }

    public static function decodeList(string $raw): array
    {
        $body = self::uniqueKeys($raw);
        self::require(is_array($body));
        return $body;
    }

    private static function uniqueKeys(string $raw): mixed
    {
        $body = json_decode($raw, false, 10, JSON_THROW_ON_ERROR);
        // After JSON syntax validation only object separators remain outside string tokens.
        // A repeated key (including an escaped equivalent) was collapsed by json_decode.
        $tokens = preg_replace('~"(?:[^"\\\\]++|\\\\.)*+"~s', '', $raw);
        self::require(is_string($tokens) && substr_count($tokens, ':') === self::members($body));
        return $body;
    }

    public static function parse(string $action, string $raw): object
    {
        self::require(strlen($raw) <= self::LIMIT);
        $body = self::decode($raw);
        if ($action === 'observe' || $action === 'disable') {
            self::require(!(array)$body);
            return $body;
        }
        self::require(is_string($body->expectedRevision ?? null)
            && preg_match('/^(0|[1-9][0-9]*)$/D', $body->expectedRevision));
        if ($action === 'resume') {
            self::require(count((array)$body) === 2 && self::id($body->eventId ?? null));
            return $body;
        }
        if ($action === 'enable' || $action === 'retire') {
            self::require($action === 'enable' ? count((array)$body) === 1
                : count((array)$body) === 2 && ($body->confirmRetire ?? null) === true);
            return $body;
        }
        if ($action === 'cleanup') {
            self::require(count((array)$body) === 3 && is_object($body->mapping ?? null)
                && !property_exists($body->mapping, 'metadata')
                && in_array($body->mapping->addressType ?? null, ['Static', 'Direct', 'Dynamic'], true)
                && is_string($body->mappingVersion ?? null) && preg_match('/^[1-9][0-9]*$/D', $body->mappingVersion));
            $items = [$body->mapping];
            $deletes = [];
        } elseif ($action === 'check') {
            self::require(count((array)$body) === 2 && is_array($body->candidates ?? null));
            $items = $body->candidates;
            $deletes = [];
        } else {
            self::require($action === 'apply' && count((array)$body) === 3
                && is_array($body->upsert ?? null) && is_array($body->delete ?? null));
            $items = [];
            foreach ($body->upsert as $op) {
                self::require(in_array($op->intent ?? null, ['Create', 'Update', 'Restore'], true) && is_object($op->mapping ?? null)
                    && count((array)$op) === 2);
                $items[] = $op->mapping;
            }
            $deletes = $body->delete;
        }
        self::require(($items || $deletes) && count($items) + count($deletes) <= 8);
        $seen = [];
        foreach ($items as $item) {
            if (is_object($item) && ($item->addressType ?? null) === 'Dynamic') {
                self::require(!property_exists($item, 'externalAddress'));
                $item->externalAddress = '';
            }
            self::require(is_object($item));
            if (property_exists($item, 'metadata')) {
                self::require(is_object($item->metadata));
                $item->metadata = self::metadata((array)$item->metadata);
            }
            self::require(count((array)$item) === count(self::FIELDS) + (int)isset($item->metadata));
            foreach (self::FIELDS as $field) {
                $value = $item->$field ?? null;
                self::require(str_ends_with($field, 'Port') ? is_int($value) : is_string($value));
            }
            // Normalize before identity, conflict and cleanup checks. Keep malformed
            // literals intact so the policy can reject them per item.
            foreach (['externalAddress', 'targetAddress'] as $field) {
                $item->$field = IpAddress::canonical($item->$field) ?? $item->$field;
            }
            $deletes[] = $item->mappingId;
        }
        foreach ($deletes as $id) {
            self::require(self::id($id));
            self::require(!isset($seen[$id]), 'DuplicateId');
            $seen[$id] = true;
        }
        return $body;
    }
}
