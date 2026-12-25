<?php

namespace Clemon\ExternalNat\Api;

use Clemon\ExternalNat\Snapshot;
use OPNsense\Base\ApiControllerBase;

class V1Controller extends ApiControllerBase
{
    public function capabilitiesAction(): array
    {
        return $this->read(true);
    }

    public function statusAction(): array
    {
        return $this->read(false);
    }

    private function read(bool $capabilities): array
    {
        $this->response->setHeader('Cache-Control', 'no-store');
        $result = ['apiVersion' => 'v1', 'revision' => null];
        if (!$this->request->isGet()) {
            $this->response->setStatusCode(405, 'Method Not Allowed');
            $this->response->setHeader('Allow', 'GET');
            return $result + ['error' => ['code' => 'InvalidRequest']];
        }
        if ($this->request->getRawBody() !== '') {
            $this->response->setStatusCode(400, 'Bad Request');
            return $result + ['error' => ['code' => 'InvalidRequest']];
        }

        $snapshot = Snapshot::fetch();
        if ($snapshot === null) {
            $this->response->setStatusCode(503, 'Service Unavailable');
            return $result + ['error' => ['code' => 'EvidenceIncomplete']];
        }
        $result['revision'] = $snapshot['revision'];
        if ($capabilities) {
            // Discovery only. Neither full v1 nor cleanup operations are available.
            return $result + [
                'pluginVersion' => $snapshot['pluginVersion'],
                'platformVersion' => $snapshot['platformVersion'],
                'apiVersions' => [],
                'cleanupVersions' => [],
                'permissions' => ['Read'],
                'profiles' => [],
                'addressFacts' => [],
            ];
        }

        // Until observation is implemented, absence of evidence cannot prove cleanup.
        return $result + [
            'changeToken' => null,
            'health' => 'Unknown',
            'reasons' => ['EvidenceIncomplete'],
            'lastInspectionAt' => null,
            'lastAccessAt' => null,
            'capacity' => ['used' => null, 'limit' => $snapshot['capacity']],
            'protection' => [
                'complete' => false,
                'emergencyDisabled' => null,
                'retiring' => null,
                'incidents' => [],
            ],
        ];
    }
}
