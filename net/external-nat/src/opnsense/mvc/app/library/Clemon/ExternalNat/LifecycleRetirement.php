<?php

namespace Clemon\ExternalNat;

use DomainException;

/** Local administrator only. Controller handoff is an explicit operator attestation. */
final class LifecycleRetirement
{
    private const CLEARED = [
        'registerAnchors' => false, 'rules' => [], 'sharing' => [], 'maxMappings' => 0, 'maxEndpoints' => 0,
    ];

    public function __construct(private readonly StateStore $store)
    {
    }

    public function detach(string $revision, bool $confirmHandoff, bool $confirmGlobal): array
    {
        if (!$confirmHandoff || !$confirmGlobal) {
            throw new DomainException('ConfirmationRequired');
        }
        $plan = $this->store->firewallLocked(function () use ($revision) {
            $state = $this->retired();
            if ($state['revision'] !== $revision) {
                throw new DomainException('StaleRevision');
            }
            // FreeBSD rejects scoped reads of an absent child. Otherwise require both
            // canonical tail hooks and a stable empty child, including nested anchors.
            $reload = !RuntimeReader::mountAbsent();
            if ($reload && (!$state['registerAnchors'] || !PfObservation::emptyAnchor(RuntimeReader::pf(...)))) {
                throw new DomainException('AnchorNotEmptyOrUnconfirmed');
            }
            $this->checkProtection($state);
            $cleared = array_replace($state, self::CLEARED);
            if ($cleared !== $state) {
                $state = $this->store->saveMappings($cleared);
            }
            return ['revision' => $state['revision'], 'reload' => $reload];
        });

        // Native reload takes its own exclusive filter lock. If interrupted, leave
        // registration disabled. Without ownership, never repeat a global reload.
        if ($plan['reload'] && !NativeReload::run()) {
            throw new DomainException('ReloadUnconfirmed');
        }
        $result = $this->verify();
        if ($result['revision'] !== $plan['revision']) {
            throw new DomainException('StaleRevision');
        }
        return $result + ['reloadConfirmed' => $plan['reload'] ? true : null];
    }

    /** Read-only local evidence. Never infer controller handoff from an empty PF. */
    public function verify(): array
    {
        return $this->store->firewallLocked(function () {
            $state = $this->retired();
            if (array_replace($state, self::CLEARED) !== $state || !RuntimeReader::mountAbsent()) {
                throw new DomainException('RemovalUnconfirmed');
            }
            $this->checkProtection($state);
            return ['revision' => $state['revision'], 'registerAnchors' => false,
                'localRemovalVerified' => true, 'controllerHandoffVerified' => false];
        });
    }

    private function retired(): array
    {
        $state = $this->store->mappings();
        if (!$state['retiring'] || $state['records'] || $state['orphans'] || $state['incidents'] || $state['rollbackId']) {
            throw new DomainException('RetirementIncomplete');
        }
        $this->checkProtection($state);
        return $state;
    }

    private function checkProtection(array $state): void
    {
        $signal = RestoreAudit::latest();
        if ($this->store->registerBlocked() || $this->store->disabling() || ($signal && $signal !== $state['audit'])) {
            throw new DomainException('GatewayProtected');
        }
    }
}
