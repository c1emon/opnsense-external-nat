<?php
// Exercise the module guard even when the native ACL grants wildcard access.
namespace OPNsense\Mvc\Exceptions;

class InvalidUriException extends \RuntimeException
{
}

namespace Clemon\ExternalNat;

use OPNsense\Mvc\Exceptions\InvalidUriException;

if (PHP_SAPI !== 'cli' || getenv('ENAT_DISPOSABLE_LAB') !== '1') {
    exit(2);
}
require '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/CanonicalRoute.php';

class ParentRoute
{
    public bool $initialized = false;
    public object $request;

    public function __construct(private string $uri)
    {
        $this->request = $this;
    }

    public function getURI(): string
    {
        return $this->uri;
    }

    public function initialize()
    {
        $this->initialized = true;
    }
}

foreach (['/api/%s/v1/status', '/api/%s/settings/get', '/ui/%s', '/ui/%s?test=1'] as $pattern) {
    foreach (['external_nat', 'externalnat', 'ExternalNat', 'external-nat'] as $module) {
        $route = new class (sprintf($pattern, $module)) extends ParentRoute {
            use CanonicalRoute;
        };
        try {
            $route->initialize();
        } catch (InvalidUriException $error) {
            if ($module !== 'external_nat') {
                continue;
            }
            throw $error;
        }
        if (!$route->initialized || $module !== 'external_nat') {
            throw new \LogicException('Unexpected route result');
        }
    }
}
echo "Canonical API/UI module and parent initialization: OK\n";
