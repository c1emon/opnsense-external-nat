<?php

namespace Clemon\ExternalNat\Api;

use Clemon\ExternalNat\CanonicalRoute;
use Clemon\ExternalNat\Snapshot;
use Clemon\ExternalNat\InterfaceQuery;
use OPNsense\Base\ApiControllerBase;
use OPNsense\Core\Backend;

class V1Controller extends ApiControllerBase
{
    use CanonicalRoute;

    public function interfacesAction(): array
    {
        $this->response->setHeader('Cache-Control', 'no-store');
        $result = ['apiVersion' => 'v1', 'revision' => null];
        if (!$this->request->isPost()) {
            $this->response->setStatusCode(405, 'Method Not Allowed');
            $this->response->setHeader('Allow', 'POST');
            return $result + ['error' => ['code' => 'InvalidRequest']];
        }
        try {
            $type = strtolower(str_replace(' ', '', $this->request->getHeader('CONTENT_TYPE')));
            if (!in_array($type, ['application/json', 'application/json;charset=utf-8'], true)) {
                throw new \InvalidArgumentException();
            }
            $families = InterfaceQuery::families($this->request->getRawBody());
        } catch (\JsonException | \InvalidArgumentException $error) {
            $this->response->setStatusCode(400, 'Bad Request');
            return $result + ['error' => ['code' => 'InvalidRequest']];
        }
        try {
            $raw = (new Backend())->configdRun('external-nat interfaces', false, 10);
            $data = InterfaceQuery::response($raw, $families);
            if (isset($data['error'])) {
                $this->response->setStatusCode(403, 'Forbidden');
            }
            return ['apiVersion' => 'v1'] + $data;
        } catch (\Throwable $error) {
            $this->response->setStatusCode(503, 'Service Unavailable');
            return $result + ['error' => ['code' => 'EvidenceIncomplete']];
        }
    }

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
