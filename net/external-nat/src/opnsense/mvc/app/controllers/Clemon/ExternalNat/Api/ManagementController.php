<?php

namespace Clemon\ExternalNat\Api;

use Clemon\ExternalNat\CanonicalRoute;
use Clemon\ExternalNat\ManagementAction;
use OPNsense\Base\ApiControllerBase;

class ManagementController extends ApiControllerBase
{
    use CanonicalRoute;
    use ManagementAction;

    public function statusAction(): array
    {
        return $this->manage('management/status', 'status', get: true, readOnly: true);
    }

    public function mappingsAction(): array
    {
        return $this->manage('management/mappings', 'mappings', readOnly: true);
    }

    public function detailAction(): array
    {
        return $this->manage('management/detail', 'detail', readOnly: true);
    }

    public function verifyAction(): array
    {
        return $this->manage('management/verify', 'verifyruntime', readOnly: true);
    }
}
