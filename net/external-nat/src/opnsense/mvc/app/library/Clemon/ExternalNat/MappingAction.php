<?php

namespace Clemon\ExternalNat;

trait MappingAction
{
    private function mapping(string $action): array
    {
        $this->response->setHeader('Cache-Control', 'no-store');
        $result = in_array($action, MappingRequest::MAINTENANCE, true) ? [] : ['apiVersion' => 'v1', 'revision' => null];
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
}
