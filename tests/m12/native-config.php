<?php
// Run only on a disposable 26.7 Nano VM. This file is outside the package.
// Each process points Core\Config at a synthetic file before its first use.

use Clemon\ExternalNat\StateStore;
use OPNsense\Core\Config;

if (PHP_SAPI !== 'cli' || getenv('ENAT_DISPOSABLE_LAB') !== '1') {
    exit(2);
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function saveField(Config $config, string $field, string $value): void
{
    $config->lock(true);
    try {
        $config->object()->lab->{$field} = $value;
        $config->save(null, false);
    } finally {
        $config->unlock();
    }
}

function child(string $action): void
{
    $process = proc_open([PHP_BINARY, __FILE__, $action], [], $pipes);
    check(is_resource($process) && proc_close($process) === 0, "child failed: $action");
}

$action = $argv[1] ?? 'run';
if ($action === 'run') {
    umask(0077);
    $dir = '/tmp/enat-' . bin2hex(random_bytes(8));
    check(mkdir($dir, 0700) && chdir($dir), 'create isolated directory');
    $xml = '<opnsense><system><timezone>Etc/UTC</timezone></system>'
        . '<lab><revision>0</revision><other>0</other></lab></opnsense>';
    check(file_put_contents('config.xml', $xml) === strlen($xml), 'seed fixture');
}
$dir = getcwd();
check(preg_match('#^/tmp/enat-[a-f0-9]{16}$#D', $dir) === 1, 'unexpected working directory');
check(realpath('config.xml') === "$dir/config.xml" && !is_link('config.xml'), 'unsafe fixture');
require '/usr/local/opnsense/mvc/script/load_phalcon.php';
check($phalcon_config->update('application.configDir', $dir), 'no configDir');
check($phalcon_config->application->configDir === $dir, 'unexpected configDir');
$config = Config::getInstance();
$store = new StateStore("$dir/db", "$dir/operation.lock");
$lab = $config->object()->lab;
check(isset($lab->revision, $lab->other), 'unexpected config');

switch ($action) {
    case 'other':
        saveField($config, 'other', '1');
        exit;
    case 'stop':
        saveField($config, 'revision', '3');
        exit;
    case 'isolated-stop':
        $db = new SQLite3('db/state.sqlite', SQLITE3_OPEN_READWRITE);
        $db->enableExceptions(true);
        $db->exec('BEGIN IMMEDIATE');
        $db->exec('UPDATE gateway SET revision = 3');
        $db->exec('UPDATE fixture SET stopped = 1');
        $db->exec('COMMIT');
        $db->close();
        exit;
    case 'legacy':
        // config.inc binds the global $config array. Its singleton already points to the fixture.
        require_once 'util.inc';
        require_once 'config.inc';
        check($config['lab']['revision'] === '2', 'unexpected legacy snapshot');
        child('stop');
        check((string)simplexml_load_file('config.xml')->lab->revision === '3', 'stop not persisted');
        $before = file_get_contents('config.xml');
        child('isolated-stop');
        check(file_get_contents('config.xml') === $before, 'database writer modified XML');
        $config['lab']['other'] = '4';
        check(is_array(write_config('Isolated late save', false)), 'legacy save failed');
        exit;
    case 'restored':
        check($config->isValid() && (string)$lab->revision === '2', 'unexpected restored state');
        printf("After automatic restore: revision=%s, valid=%d\n", $lab->revision, $config->isValid());
        exit;
    case 'run':
        break;
    default:
        exit(2);
}

// A plugin that takes a fresh native lock at each save must preserve the other edit.
saveField($config, 'revision', '1');
child('other');
saveField($config, 'revision', '2');
$after = simplexml_load_file('config.xml')->lab;
check((string)$after->revision === '2' && (string)$after->other === '1', 'interleaved save lost data');
echo "Interleaved saves with reload: preserved both fields\n";

// Compare a late read/modify/save without reloading against lock(true) on both sides.
foreach ([false, true] as $reload) {
    $config->lock(true);
    $config->unlock();
    $old = $config->object()->lab;
    child('stop');
    check((string)simplexml_load_file('config.xml')->lab->revision === '3', 'stop not persisted');
    if ($reload) {
        saveField($config, 'other', '3');
    } else {
        $old->other = '2';
        $config->save(null, false);
    }
    $after = simplexml_load_file('config.xml')->lab;
    printf("Late save reload=%d revision=%s other=%s\n", $reload, $after->revision, $after->other);
    if ($reload) {
        check((string)$after->revision === '3' && (string)$after->other === '3', 'fresh view lost data');
    }
    saveField($config, 'revision', '2');
}

$store->initialize();
$db = new SQLite3('db/state.sqlite', SQLITE3_OPEN_READWRITE);
$db->enableExceptions(true);
$db->exec('CREATE TABLE fixture (stopped INTEGER NOT NULL)');
$db->exec('INSERT INTO fixture VALUES (0)');
$db->exec('UPDATE gateway SET revision = 2');
$db->close();
child('legacy');
$after = simplexml_load_file('config.xml')->lab;
printf("Late write_config revision=%s other=%s\n", $after->revision, $after->other);
check((string)$after->other === '4' && $store->snapshot()['revision'] === '3', 'interleaved change lost');
$before = file_get_contents('config.xml');
$store->enableAnchors('3');
check(file_get_contents('config.xml') === $before, 'settings overwrote late admin edit');
saveField($config, 'revision', '2');

// Only a synthetic file is damaged. No live configuration or backups are used.
check(mkdir('backup', 0700), 'unexpected backup directory');
$backup = 'backup/config-1000000000.000001.xml';
check(copy('config.xml', $backup), 'seed backup');
saveField($config, 'revision', '3');
check(file_put_contents('config.xml', '<opnsense>') === 10, 'damaged fixture');
child('restored');
check((string)simplexml_load_file('config.xml')->lab->revision === '2', 'restore not triggered');
$db = new SQLite3('db/state.sqlite', SQLITE3_OPEN_READONLY);
check($db->querySingle('SELECT stopped FROM fixture') === 1, 'stop lost');
$db->close();
check($store->snapshot() === ['revision' => '4', 'capacity' => 0, 'registerAnchors' => true], 'settings lost');
echo "Late admin save and XML restore: independent revision=4, simulated stop=1, anchors=1\n";
check(unlink('db/state.sqlite') && rmdir('db') && unlink('operation.lock'), 'database cleanup');
check(unlink($backup) && rmdir('backup') && unlink('config.xml'), 'fixture cleanup');
check(chdir('/tmp') && rmdir($dir), 'directory cleanup');
