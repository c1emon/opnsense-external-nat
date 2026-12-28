<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/sharing.php';

InterfaceFacts::$addresses = ['10.40.0.2'];
configure($store, $service, ['rules' => [['addressTypes' => ['Dynamic']] + rule()]]);
$op = example('create-delete')[1]->request->body->upsert[0];
unset($op->mapping->externalAddress);
$op->mapping->addressType = 'Dynamic';
verify(applyBatch($store, $service, [$op])['results'][0]['outcome'] === 'Accepted');
$owner = $store->mappings()['records']['@m-a'];
$key = '@m-a/10.40.0.2';

// Losing the address immediately after a load retires the child during withdrawal.
// A warning must never lead to a second cleanup with a partially reconstructed row.
$loseAfterLoad = static function () use ($store, $service, $owner): void {
    StaticAnchor::$afterLoad = static function (): void {
        InterfaceFacts::$addresses = [];
    };
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        throw new \ErrorException($message, 0, $level, $file, $line);
    }, E_WARNING);
    try {
        $service->inspectCycle();
    } finally {
        restore_error_handler();
    }
    $records = $store->mappings()['records'];
    verify(!StaticAnchor::$afterLoad && !StaticAnchor::$live && array_keys($records) === ['@m-a']);
    verify($records['@m-a']['mappingVersion'] === $owner['mappingVersion']
        && $records['@m-a']['reason'] === 'WaitingForAddress');
};

InterfaceFacts::$monotonic += 60000;
$loseAfterLoad();
InterfaceFacts::$addresses = ['10.40.0.2'];
$service->inspectCycle();
verify(isset(StaticAnchor::$live[$key]) && $store->mappings()['records'][$key]['result'] === 'Succeeded');
// Force same-version repair and lose the address on that load as well.
StaticAnchor::$live = [];
$loseAfterLoad();

// Address loss alone is recoverable. An incomplete check after the success
// was saved must still stop the owner, even with an exit already journaled.
InterfaceFacts::$addresses = ['10.40.0.2'];
StaticAnchor::$afterLoad = static function (): void {
    $read = 2;
    StaticAnchor::$onRead = static function () use (&$read): void {
        if (--$read === 0) {
            StaticAnchor::$onRead = null;
            InterfaceFacts::$addresses = [];
            RuntimeReader::$failOn = 1;
        }
    };
};
$service->inspectCycle();
$stopped = $store->mappings()['records']['@m-a'];
verify(!StaticAnchor::$live && $stopped['phase'] === 'Stopped' && $stopped['reason'] === 'RecoveryBlocked');
