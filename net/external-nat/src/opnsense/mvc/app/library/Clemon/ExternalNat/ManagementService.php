<?php

namespace Clemon\ExternalNat;

use DomainException;
use InvalidArgumentException;
use Throwable;

/** Local administrator actions. Never dispatch a caller-supplied console command. */
final class ManagementService
{
    public function __construct(private readonly StateStore $store)
    {
    }

    public function execute(string $action, string $raw): array
    {
        if ($action === 'settings' && $raw === '') {
            $state = $this->store->mappings();
            $usage = StaticAllocation::usage($state['records']);
            return ['configuration' => StateStore::configuration($state), 'registerAnchors' => $state['registerAnchors'],
                'usedMappings' => $usage['mappings'], 'usedEndpoints' => $usage['endpoints']];
        }
        try {
            $body = (array)MappingRequest::decode($raw);
        } catch (\JsonException) {
            throw new InvalidArgumentException('InvalidRequest');
        }
        if ($action === 'retry' && !$body) {
            return (new MappingService($this->store))->retryWithdrawals(reportProtection: true);
        }
        try {
            if ($action === 'preflight' || $action === 'commit') {
                foreach (['sharing', 'stabilitySeconds', 'inspectionMinutes'] as $field) {
                    if (!array_key_exists($field, $body)) {
                        throw new InvalidArgumentException("Invalid $field");
                    }
                }
                return $this->configure(StaticPolicy::decoded($body), $action === 'preflight');
            }
            return (new ManagementSetup($this->store))->execute($action, $body);
        } catch (PolicyConflict $error) {
            throw new DomainException($error->reason, previous: $error);
        }
    }

    /** Shared with the local console. A later PF failure cannot undo a confirmed commit. */
    public function configure(array $config, bool $preview): array
    {
        $service = new MappingService($this->store);
        $confirmed = $service->configure($config, $preview);
        if ($preview) {
            return $confirmed;
        }
        if ($confirmed['rebindRequired']) {
            try {
                $confirmed['recalculation'] = $service->recalculate();
            } catch (Throwable) {
                $confirmed['recalculation'] = ['error' => 'EvidenceIncomplete'];
                syslog(LOG_ERR, 'External NAT recalculation unconfirmed');
            }
        }
        return $confirmed;
    }
}
