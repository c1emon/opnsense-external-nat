<?php
// MVC plumbing only. No authentication or configd transport in this test.
namespace OPNsense\Core;

class Backend
{
    public static array $data;
    public function configdRun(string $command): string
    {
        return json_encode(self::$data[$command], JSON_THROW_ON_ERROR);
    }
}

class ACL
{
    public function isPageAccessible(): bool { return true; }
    public function hasPrivilege(): bool { return false; }
}

namespace OPNsense\Base;

class ApiControllerBase
{
    public $request;
    public $response;
    public $body = '';
    public $code = 200;
    public function __construct() { $this->request = $this->response = $this; }
    public function isGet(): bool { return $this->body === ''; }
    public function isPost(): bool { return !$this->isGet(); }
    public function getRawBody(): string { return $this->body; }
    public function getUserName(): string { return 'lab'; }
    public function getHeader(): string { return 'application/json'; }
    public function setHeader(): void {}
    public function setStatusCode(int $code): void { $this->code = $code; }
}

namespace Clemon\ExternalNat;
use OPNsense\Core\Backend;

require __DIR__ . '/../support/common.php';
$root = __DIR__ . '/../../net/external-nat/src/opnsense/mvc/app';
$lib = "$root/library/Clemon/ExternalNat";
classes($lib);
require "$root/controllers/Clemon/ExternalNat/Api/V1Controller.php";
$api = new Api\V1Controller();
$snapshot = ['emergencyDisabled' => false, 'retiring' => false, 'disabling' => false, 'saveFailed' => false, 'sharing' => [],
    'policyUnreadable' => false, 'pending' => false, 'runtimeKnown' => true, 'incidents' => [],
    'stabilitySeconds' => 60, 'inspectionMinutes' => 1,
    'inspection' => ['ready' => true], 'revision' => '3', 'interface' => 'lan', 'authorized' => true, 'combinations' => ['IPv4/DNAT/TCP/Static'], 'registerAnchors' => true,
    'usage' => ['mappings' => 2, 'endpoints' => 1], 'maxMappings' => 0, 'maxEndpoints' => 0, 'pluginVersion' => 'lab', 'platformVersion' => 'lab'];
Backend::$data['external-nat snapshot'] = $snapshot;
$caps = $api->capabilitiesAction();
verify($api->statusAction()['usage'] === $snapshot['usage']);
verify($caps['compatibility'] === 'Unsupported' && $caps['permissions'] === ['Read', 'Write']
    && $caps['profiles'] === []);
Backend::$data['external-nat snapshot'] = [
    'pluginVersion' => '0.10.0', 'platformVersion' => '26.7', 'verifiedBuild' => true,
] + $snapshot;
$caps = $api->capabilitiesAction();
verify($caps['compatibility'] === 'Unsupported' && !$caps['profiles']);
foreach ([null, (object)[], [['multipleExternalEntries' => ['Other']]]] as $broken) {
    Backend::$data['external-nat snapshot']['sharing'] = $broken;
    verify(Snapshot::fetch() === null);
}
Backend::$data['external-nat snapshot']['sharing'] = [];
Backend::$data['external-nat snapshot']['authorized'] = false;
Backend::$data['external-nat snapshot']['combinations'] = [];
verify(!$api->capabilitiesAction()['profiles']);
Backend::$data['external-nat interfaces'] = ['revision' => '4', 'interfaces' => []];
$api->body = '{}';
verify($api->interfacesAction()['interfaces'] === [] && $api->code === 200);
$api->body = '{"queries":[{"interface":"lan","family":"IPv4"}]}';
verify($api->interfacesAction()['error']['code'] === 'LocalDenied' && $api->code === 403);
$api->body = '{"queries":[]}';
verify($api->interfacesAction()['error']['code'] === 'InvalidRequest' && $api->code === 400);
echo "MVC capability and interface cases passed\n";
