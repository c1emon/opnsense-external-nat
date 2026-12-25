<?php

namespace Clemon\ExternalNat;

use OPNsense\Mvc\Exceptions\InvalidUriException;

trait CanonicalRoute
{
    public function initialize()
    {
        // The native router also resolves case-insensitive module names without underscores.
        // Keep the path fixed even for users with wildcard ACLs.
        $path = explode('?', $this->request->getURI(), 2)[0];
        if (!preg_match('~^/(?:api|ui)/external_nat(?:/|$)~D', $path)) {
            throw new InvalidUriException('Invalid module path');
        }
        parent::initialize();
    }
}
