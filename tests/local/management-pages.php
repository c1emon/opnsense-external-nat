<?php
// Exercise the page controller and packaged resources without Phalcon or a browser.
namespace OPNsense\Mvc\Exceptions;

class InvalidUriException extends \RuntimeException {}

namespace OPNsense\Core;

class ACL
{
    public static array $paths = [];
    public static bool $readOnly = false;
    public function isPageAccessible($user, $path): bool { return isset(self::$paths[$path]); }
    public function hasPrivilege($user, $key): bool { return $key === 'user-config-readonly' && self::$readOnly; }
}

namespace OPNsense\Base;

class IndexController
{
    public $request;
    public $response;
    public $view;
    public array $headers = [];

    public function __construct(public string $uri, public bool $get)
    {
        $this->request = $this->response = $this;
        $this->view = new class {
            public string $section;
            public bool $canSettings, $canSave, $canMaintain, $canDisable;
            public ?string $template = null;
            public function pick($template) { $this->template = $template; }
        };
    }
    public function getUserName() { return 'local'; }
    public function getURI() { return $this->uri; }
    public function isGet() { return $this->get; }
    public function setHeader($name, $value) { $this->headers[$name] = $value; }
}

namespace Clemon\ExternalNat;

use OPNsense\Core\ACL;
use OPNsense\Mvc\Exceptions\InvalidUriException;

require __DIR__ . '/../support/common.php';
$base = __DIR__ . '/../../net/external-nat/src/opnsense/mvc/app';
require "$base/library/Clemon/ExternalNat/autoload.php";
require "$base/controllers/Clemon/ExternalNat/IndexController.php";
$model = "$base/models/Clemon/ExternalNat";
$menu = simplexml_load_file("$model/Menu/Menu.xml");
$home = (string)$menu->Services->ExternalNat['url'];
verify($home === '/ui/external_nat');
$acl = simplexml_load_file("$model/ACL/ACL.xml");
$volt = file_get_contents("$base/views/Clemon/ExternalNat/index.volt");
$pages = ['status', 'mappings', 'settings', 'maintenance', 'setup'];
foreach (array_merge($pages, ['common', 'presentation', 'protection', 'settings-editor']) as $resource) {
    if (in_array($resource, $pages, true)) {
        $partial = "Clemon/ExternalNat/$resource";
        verify(str_contains($volt, "partial('$partial')") && is_file("$base/views/$partial.volt"), $partial);
    }
    $script = "js/external_nat/$resource.js";
    verify(str_contains($volt, "/ui/$script") && is_file("$base/../../www/$script"), $script);
}

function page(string $section, array $roles, ?array $flags, bool $readOnly = false, string $suffix = '', bool $get = true): void
{
    global $home, $acl, $volt;
    ACL::$paths = [];
    ACL::$readOnly = $readOnly;
    foreach ($roles as $role) {
        foreach ($acl->{"page-external-nat-$role"}->patterns->pattern as $path) {
            ACL::$paths['/' . $path] = true;
        }
    }
    $route = $section === 'status' ? $home : "$home/index/$section";
    $action = $section === 'status' ? 'indexAction' : $section . 'Action';
    $controller = new IndexController($route . $suffix, $get);
    $case = "$section " . implode('+', $roles) . $suffix;
    $view = $controller->view;
    try {
        $controller->$action();
    } catch (InvalidUriException) {
        verify($flags === null && $view->template === null, $case);
        return;
    }
    verify($flags !== null && isset(ACL::$paths[$route]), $case);
    verify(str_contains($volt, 'href="' . $route . '"'), $route);
    verify($controller->headers['Cache-Control'] === 'no-store');
    verify($view->template === 'Clemon/ExternalNat/index' && $view->section === $section, $case);
    foreach (['canSettings', 'canSave', 'canMaintain', 'canDisable'] as $flag) {
        verify($view->$flag === in_array($flag, $flags, true), "$case $flag");
    }
}

page('status', ['view'], [], suffix: '?tab=1');
page('mappings', ['view'], []);
page('settings', ['view'], null);
page('maintenance', ['view', 'emergency'], null);
page('settings', ['view', 'policy'], ['canSettings', 'canSave']);
page('maintenance', ['view', 'operations'], ['canMaintain']);
page('status', ['view', 'emergency'], ['canDisable']);
$all = ['view', 'policy', 'operations', 'emergency'];
page('settings', $all, ['canSettings'], readOnly: true);
page('maintenance', $all, null, readOnly: true);
page('status', ['read', 'write', 'policy', 'operations', 'emergency'], null);
page('mappings', $all, null, suffix: '/');
page('status', $all, null, get: false);
