<?php

namespace Clemon\ExternalNat;

class IndexController extends \OPNsense\Base\IndexController
{
    public function indexAction()
    {
        $this->view->pick('Clemon/ExternalNat/index');
    }
}
