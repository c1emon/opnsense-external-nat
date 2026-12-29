<?php

namespace Clemon\ExternalNat;

use OPNsense\Core\ACL;
use OPNsense\Mvc\Exceptions\InvalidUriException;

class IndexController extends \OPNsense\Base\IndexController
{
    use CanonicalRoute;

    public function indexAction()
    {
        $this->page('status');
    }

    public function mappingsAction()
    {
        $this->page('mappings');
    }

    public function settingsAction()
    {
        $this->page('settings');
    }

    public function maintenanceAction()
    {
        $this->page('maintenance');
    }

    private function page(string $name): void
    {
        $acl = new ACL();
        $user = $this->getUserName();
        $can = static fn(string $path) => $acl->isPageAccessible($user, '/api/external_nat/' . $path);
        $write = !$acl->hasPrivilege($user, 'user-config-readonly');
        $settings = $can('settings/get');
        $maintenance = $write && $can('maintenance/initialize');
        $path = '/ui/external_nat' . ($name === 'status' ? '' : '/index/' . $name);
        if (!$this->request->isGet() || explode('?', $this->request->getURI(), 2)[0] !== $path
            || !$acl->isPageAccessible($user, '/ui/external_nat')
            || ($name === 'settings' && !$settings) || ($name === 'maintenance' && !$maintenance)) {
            throw new InvalidUriException('Unavailable page');
        }
        $this->response->setHeader('Cache-Control', 'no-store');
        $this->view->section = $name;
        $this->view->canSettings = $settings;
        $this->view->canSave = $write && $can('settings/commit');
        $this->view->canMaintain = $maintenance;
        $this->view->canDisable = $write && $can('maintenance/disable');
        $this->view->pick('Clemon/ExternalNat/index');
    }
}
