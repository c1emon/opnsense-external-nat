<?php

namespace Clemon\ExternalNat\Api;

use Clemon\ExternalNat\CanonicalRoute;
use Clemon\ExternalNat\MappingAction;
use Clemon\ExternalNat\MappingRequest;
use OPNsense\Core\ACL;
use Clemon\ExternalNat\Snapshot;
use Clemon\ExternalNat\InterfaceQuery;
use OPNsense\Base\ApiControllerBase;
use OPNsense\Core\Backend;

class V1Controller extends ApiControllerBase
{
    use CanonicalRoute;
    use MappingAction;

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
        return $this->write('apply');
    }

    public function resumeAction(): array
    {
        return $this->write('resume');
    }

    private function write(string $action): array
    {
        if (!$this->canWrite()) {
            $this->response->setHeader('Cache-Control', 'no-store');
            $this->response->setStatusCode(403, 'Forbidden');
            return ['apiVersion' => 'v1', 'revision' => null, 'error' => ['code' => 'LocalDenied']];
        }
        return $this->mapping($action);
    }

    private function canWrite(): bool
    {
        $acl = new ACL();
        return $acl->isPageAccessible($this->getUserName(), '/api/external_nat/v1/apply')
            && $acl->isPageAccessible($this->getUserName(), '/api/external_nat/v1/resume')
            && !$acl->hasPrivilege($this->getUserName(), 'user-config-readonly');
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
            $queries = InterfaceQuery::queries($raw);
        } catch (\JsonException | \InvalidArgumentException $error) {
            $this->response->setStatusCode(400, 'Bad Request');
            return $result + ['error' => ['code' => 'InvalidRequest']];
        }
        try {
            $raw = (new Backend())->configdRun('external-nat interfaces', false, 10);
            $data = InterfaceQuery::response($raw, $queries);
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
        $result['limits'] = Snapshot::limits($snapshot);
        if (!$capabilities) {
            return $result + Snapshot::status($snapshot);
        }
        $acl = new ACL();
        $permissions = ['Read'];
        foreach (['capabilities', 'status', 'interfaces', 'check', 'observe'] as $action) {
            if (!$acl->isPageAccessible($this->getUserName(), "/api/external_nat/v1/$action")) {
                $permissions = [];
                break;
            }
        }
        if ($this->canWrite()) {
            $permissions[] = 'Write';
        }
        $result['permissions'] = $permissions;
        return $result + Snapshot::capabilities($snapshot);
    }
}
