<?php

namespace Clemon\ExternalNat\Api;

use Clemon\ExternalNat\CanonicalRoute;
use Clemon\ExternalNat\MappingChannel;
use Clemon\ExternalNat\MappingRequest;
use OPNsense\Core\ACL;
use Clemon\ExternalNat\Snapshot;
use Clemon\ExternalNat\InterfaceQuery;
use OPNsense\Base\ApiControllerBase;
use OPNsense\Core\Backend;

class V1Controller extends ApiControllerBase
{
    use CanonicalRoute;

    public function observeAction(): array
    {
        return $this->mapping('observe');
    }

    public function checkAction(): array
    {
        return $this->mapping('check');
    }

    public function applyAction(): array
    {
        if (!$this->canWrite()) {
            $this->response->setHeader('Cache-Control', 'no-store');
            $this->response->setStatusCode(403, 'Forbidden');
            return ['apiVersion' => 'v1', 'revision' => null, 'error' => ['code' => 'LocalDenied']];
        }
        return $this->mapping('apply');
    }

    private function canWrite(): bool
    {
        $acl = new ACL();
        return $acl->isPageAccessible($this->getUserName(), '/api/external_nat/v1/apply')
            && !$acl->hasPrivilege($this->getUserName(), 'user-config-readonly');
    }

    private function mapping(string $action): array
    {
        $this->response->setHeader('Cache-Control', 'no-store');
        $result = ['apiVersion' => 'v1', 'revision' => null];
        $get = $action === 'observe';
        if ($get ? !$this->request->isGet() : !$this->request->isPost()) {
            $this->response->setStatusCode(405, 'Method Not Allowed');
            $this->response->setHeader('Allow', $get ? 'GET' : 'POST');
            return $result + ['error' => ['code' => 'InvalidRequest']];
        }
        try {
            $raw = $this->request->getRawBody();
            $type = strtolower(str_replace(' ', '', $this->request->getHeader('CONTENT_TYPE')));
            if ($get ? $raw !== '' : !in_array($type, ['application/json', 'application/json;charset=utf-8'], true)) {
                throw new \InvalidArgumentException();
            }
            $raw = $get ? '{}' : $raw;
            if (strlen($raw) > MappingRequest::LIMIT) {
                $this->response->setStatusCode(413, 'Payload Too Large');
                return $result + ['error' => ['code' => 'InvalidRequest']];
            }
            MappingRequest::parse($action, $raw);
        } catch (\JsonException | \InvalidArgumentException $error) {
            $this->response->setStatusCode(400, 'Bad Request');
            $code = $error->getMessage() === 'DuplicateId' ? 'DuplicateId' : 'InvalidRequest';
            return $result + ['error' => compact('code')];
        }
        try {
            $data = MappingChannel::request($action, $raw);
            if (isset($data['error'])) {
                $this->response->setStatusCode(409, 'Conflict');
            }
            return $data;
        } catch (\Throwable $error) {
            $this->response->setStatusCode(503, 'Service Unavailable');
            return $result + ['error' => ['code' => 'EvidenceIncomplete']];
        }
    }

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
            $raw = $this->request->getRawBody();
            if (strlen($raw) > MappingRequest::LIMIT) {
                $this->response->setStatusCode(413, 'Payload Too Large');
                return $result + ['error' => ['code' => 'InvalidRequest']];
            }
            $families = InterfaceQuery::families($raw);
            if (!$families) {
                $this->response->setStatusCode(403, 'Forbidden');
                return $result + ['error' => ['code' => 'LocalDenied']];
            }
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
        $result['limits'] = [
            'maxMappings' => $snapshot['maxMappings'], 'maxEndpoints' => $snapshot['maxEndpoints'],
            'maxBatch' => 8, 'maxRequestBytes' => MappingRequest::LIMIT,
        ];
        if ($capabilities) {
            $permissions = ['Read'];
            if ($this->canWrite()) {
                $permissions[] = 'Write';
            }
            return $result + [
                'pluginVersion' => $snapshot['pluginVersion'],
                'platformVersion' => $snapshot['platformVersion'],
                'compatibility' => 'Unsupported',
                'permissions' => $permissions,
                'profiles' => !$snapshot['wanAuthorized'] ? [] : [[
                    'family' => 'IPv4', 'mode' => 'DNAT', 'protocol' => 'TCP',
                    'addressType' => 'Static', 'multipleExternalEntries' => [],
                ]],
            ];
        }

        // Static preview has no gateway protection or full inspection yet.
        return $result + [
            'changeToken' => null,
            'health' => 'Unknown',
            'usage' => ['mappings' => null, 'endpoints' => null],
            'protection' => [
                'complete' => false,
                'emergencyDisabled' => null,
                'retiring' => null,
                'incidents' => [],
            ],
        ];
    }
}
