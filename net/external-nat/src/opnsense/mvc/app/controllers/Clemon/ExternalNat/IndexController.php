<?php

namespace Clemon\ExternalNat;

class IndexController extends \OPNsense\Base\IndexController
{
    use CanonicalRoute;

    public function indexAction()
    {
        $this->view->pick('Clemon/ExternalNat/index');
    }
}
