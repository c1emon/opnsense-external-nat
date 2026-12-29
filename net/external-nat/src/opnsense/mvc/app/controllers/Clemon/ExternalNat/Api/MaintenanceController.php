<?php

namespace Clemon\ExternalNat\Api;

use Clemon\ExternalNat\CanonicalRoute;
use Clemon\ExternalNat\MappingAction;
use OPNsense\Base\ApiControllerBase;
use OPNsense\Core\ACL;

class MaintenanceController extends ApiControllerBase
{
    use CanonicalRoute;
    use MappingAction;
    use \Clemon\ExternalNat\ManagementAction;

    public function initializeAction(): array
    {
        return $this->manage('maintenance/initialize', 'initialize');
    }

    public function registerAction(): array
    {
        return $this->manage('maintenance/register', 'register');
    }

    public function reloadAction(): array
    {
        return $this->manage('maintenance/reload', 'reload');
    }

    public function verifyAction(): array
    {
        return $this->manage('maintenance/verify', 'verifyanchors');
    }

    public function retryAction(): array
    {
        return $this->manage('maintenance/retry', 'retry');
    }

    public function disableAction(): array
    {
        return $this->maintain('disable');
    }

    public function enableAction(): array
    {
        return $this->maintain('enable');
    }

    public function cleanupAction(): array
    {
        return $this->maintain('cleanup');
    }

    public function retireAction(): array
    {
        return $this->maintain('retire');
    }

    private function maintain(string $action): array
    {
        $acl = new ACL();
        $path = '/api/external_nat/maintenance/' . $action;
        if (explode('?', $this->request->getURI(), 2)[0] !== $path
            || !$acl->isPageAccessible($this->getUserName(), $path)
            || $acl->hasPrivilege($this->getUserName(), 'user-config-readonly')) {
            $this->response->setHeader('Cache-Control', 'no-store');
            $this->response->setStatusCode(403, 'Forbidden');
            return ['error' => ['code' => 'LocalDenied']];
        }
        return $this->mapping($action);
    }
}
