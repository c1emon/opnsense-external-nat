<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

// Replace only the configd transport between the MVC action and the service.
final class MappingChannel
{
    public static bool $busy = false;

    public static function request(string $action, string $raw): array
    {
        global $service;
        self::$busy = false;
        try {
            $service->dispatch($action, $raw, static function ($result) use (&$reply): void {
                $reply = $result;
            });
        } catch (FilterBusy $error) {
            self::$busy = true;
            throw $error;
        }
        return $reply;
    }
}

$api = new class {
    use MappingAction { mapping as public; }
    public $request;
    public $response;
    public string $body = '';
    public int $code = 200;
    public function __construct() { $this->request = $this->response = $this; }
    public function isGet(): bool { return $this->body === ''; }
    public function isPost(): bool { return !$this->isGet(); }
    public function getRawBody(): string { return $this->body; }
    public function getHeader(): string { return 'application/json'; }
    public function setHeader(): void {}
    public function setStatusCode(int $code): void { $this->code = $code; }
};

$core = fopen(simulatedFilterFile(), 'r+e');
verify(flock($core, LOCK_EX | LOCK_NB));
$before = $store->mappings();
$apply = example('create-delete')[1]->request->body;
$apply->expectedRevision = $before['revision'];
foreach (['observe' => '', 'apply' => json_encode($apply, JSON_THROW_ON_ERROR)] as $action => $body) {
    $api->body = $body;
    $api->code = 200;
    $reply = $api->mapping($action);
    verify(MappingChannel::$busy && $api->code === 503);
    verify($reply === ['apiVersion' => 'v1', 'revision' => null, 'error' => ['code' => 'EvidenceIncomplete']]);
    verify($store->mappings() === $before && !StaticAnchor::$writes);
}
fclose($core);
$api->code = 200;
verify($api->mapping('apply')['results'][0]['outcome'] === 'Accepted' && $api->code === 200);
$service->inspectCycle();
verify(array_keys(StaticAnchor::$live) === ['@m-a']);
