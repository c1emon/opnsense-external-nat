<?php

namespace Clemon\ExternalNat\Api;

use Clemon\ExternalNat\CanonicalRoute;
use Clemon\ExternalNat\ManagementAction;
use OPNsense\Base\ApiControllerBase;

class SettingsController extends ApiControllerBase
{
    use CanonicalRoute;
    use ManagementAction;

    public function getAction(): array
    {
        return $this->manage('settings/get', 'settings', true, true);
    }

    public function preflightAction(): array
    {
        return $this->manage('settings/preflight', 'preflight');
    }

    public function commitAction(): array
    {
        return $this->manage('settings/commit', 'commit');
    }
}
