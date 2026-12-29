<?php

namespace Clemon\ExternalNat;

use OPNsense\Core\ACL;

trait ManagementAction
{
    private function manage(string $route, string $action, bool $get = false, bool $readOnly = false): array
    {
        $this->response->setHeader('Cache-Control', 'no-store');
        $path = '/api/external_nat/' . $route;
        $acl = new ACL();
        if (explode('?', $this->request->getURI(), 2)[0] !== $path
            || !$acl->isPageAccessible($this->getUserName(), $path)
            || (!$readOnly && $acl->hasPrivilege($this->getUserName(), 'user-config-readonly'))) {
            return $this->deny(403, 'LocalDenied');
        }
        if ($get ? !$this->request->isGet() : !$this->request->isPost()) {
            $this->response->setHeader('Allow', $get ? 'GET' : 'POST');
            return $this->deny(405, 'InvalidRequest');
        }
        $raw = $this->request->getRawBody();
        if (!is_string($raw) || strlen($raw) > ManagementRequest::LIMIT) {
            return $this->deny(413, 'InvalidRequest');
        }
        $type = strtolower(str_replace(' ', '', $this->request->getHeader('CONTENT_TYPE')));
        if ($get ? $raw !== '' : !in_array($type, ['application/json', 'application/json;charset=utf-8'], true)) {
            return $this->deny(400, 'InvalidRequest');
        }
        try {
            $result = MappingChannel::exchange($action, $raw);
            if (isset($result['error'])) {
                $status = $result['error']['status'] ?? null;
                if (in_array($status, [400, 409, 503], true)) {
                    return $this->deny($status, $result['error']['code']);
                }
                throw new \RuntimeException();
            }
            if (!$result) {
                throw new \RuntimeException();
            }
            return $result;
        } catch (\Throwable) {
            return $this->deny(503, 'EvidenceIncomplete');
        }
    }

    private function deny(int $status, string $code): array
    {
        $this->response->setStatusCode($status, [
            400 => 'Bad Request', 403 => 'Forbidden', 405 => 'Method Not Allowed',
            409 => 'Conflict', 413 => 'Payload Too Large', 503 => 'Service Unavailable',
        ][$status]);
        return ['error' => compact('code')];
    }
}
