<?php

namespace Clemon\ExternalNat\Api;

use Clemon\ExternalNat\CanonicalRoute;
use Clemon\ExternalNat\Snapshot;
use OPNsense\Base\ApiControllerBase;

class SettingsController extends ApiControllerBase
{
    use CanonicalRoute;

    public function getAction(): array
    {
        $this->response->setHeader('Cache-Control', 'no-store');
        if (!$this->request->isGet()) {
            $this->response->setStatusCode(405, 'Method Not Allowed');
            $this->response->setHeader('Allow', 'GET');
            return ['error' => 'InvalidRequest'];
        }

        $settings = Snapshot::fetch();
        if ($settings === null) {
            $this->response->setStatusCode(503, 'Service Unavailable');
            return ['error' => 'EvidenceIncomplete'];
        }
        return [
            'revision' => $settings['revision'],
            'capacity' => (string)$settings['maxMappings'],
            'registerAnchors' => $settings['registerAnchors'],
            'readWan' => $settings['interface'] === 'wan' && $settings['authorized'],
        ];
    }
}
