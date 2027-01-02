<?php

namespace Clemon\ExternalNat;

final class ManagementRequest
{
    public const ACTIONS = ['settings', 'preflight', 'commit', 'initialize', 'register', 'reload', 'verifyanchors',
        'mappings', 'detail', 'verifyruntime', 'status', 'retry'];
    public const LIMIT = 262144;

    public static function execute(StateStore $store, string $action, string $raw): array
    {
        try {
            if (!in_array($action, self::ACTIONS, true) || strlen($raw) > self::LIMIT) {
                throw new \InvalidArgumentException();
            }
            if ($action === 'status' && $raw === '') {
                return ManagementStatus::read($store) + ['lastAccess' => (new GatewayAccess())->last()];
            }
            if ($action === 'mappings' || $action === 'detail') {
                return ManagementMappings::query($store, $action, $raw);
            }
            if ($action === 'verifyruntime') {
                if ((array)MappingRequest::decode($raw)) {
                    throw new \InvalidArgumentException();
                }
                return ManagementVerification::verify($store);
            }
            $operation = $action === 'verifyanchors' ? 'verifyAnchors' : $action;
            return (new ManagementService($store))->execute($operation, $raw);
        } catch (\DomainException $e) {
            return self::reject(409, $e->getMessage());
        } catch (\InvalidArgumentException | \JsonException $e) {
            return self::reject(400, $e->getMessage());
        } catch (\Throwable $error) {
            $reason = QueryDiagnostics::log('management ' . $action, $error);
            // Never suggest resubmitting a write whose outcome might already be durable.
            return self::reject(503, in_array($action, ['status', 'mappings', 'detail'], true)
                ? $reason : 'EvidenceIncomplete');
        }
    }

    private static function reject(int $status, string $message): array
    {
        $code = preg_match('/^[A-Za-z][a-zA-Z0-9 ._-]{1,95}$/D', $message) ? $message : 'InvalidRequest';
        return ['error' => compact('status', 'code')];
    }
}
