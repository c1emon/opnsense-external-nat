<?php
// Standalone CLI test of the action itself. The 26.7 web server can reject a GET
// body before dispatch. Do not bootstrap MVC or call the actual configd here.
namespace OPNsense\Base;

class ApiControllerBase
{
    public int $status = 200;
    public object $request;
    public object $response;

    public function __construct(private string $body)
    {
        $this->request = $this->response = $this;
    }

    public function isGet(): bool
    {
        return true;
    }

    public function getRawBody(): string
    {
        return $this->body;
    }

    public function setHeader(string $name, string $value): void
    {
    }

    public function setStatusCode(int $code, string $message): void
    {
        $this->status = $code;
    }
}

namespace Clemon\ExternalNat;

use Clemon\ExternalNat\Api\V1Controller;

final class Snapshot
{
    public static function fetch(): array
    {
        throw new \RuntimeException('Non-empty GET reached snapshot');
    }
}

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/CanonicalRoute.php';
require '/usr/local/opnsense/mvc/app/controllers/Clemon/ExternalNat/Api/V1Controller.php';
foreach (['capabilitiesAction', 'statusAction'] as $action) {
    foreach (['{}', '0', ' '] as $body) {
        $controller = new V1Controller($body);
        $result = $controller->$action();
        if ($controller->status !== 400 || $result !== [
            'apiVersion' => 'v1',
            'revision' => null,
            'error' => ['code' => 'InvalidRequest'],
        ]) {
            throw new \RuntimeException('Unexpected GET body result');
        }
    }
}
echo "Both GET actions rejected all three bodies before snapshot\n";
