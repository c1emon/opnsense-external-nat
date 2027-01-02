<?php
namespace Clemon\ExternalNat;

use PhpToken;
use RuntimeException;

// Target named methods only. Keep argument passing, return values and exception propagation intact.
function instrument(string $source, array $methods): string
{
    $tokens = PhpToken::tokenize($source, TOKEN_PARSE);
    $seen = [];
    foreach ($tokens as $i => $token) {
        if ($token->id !== T_FUNCTION) {
            continue;
        }
        $j = $i + 1;
        while ($tokens[$j]->isIgnorable()) {
            ++$j;
        }
        $name = $tokens[$j]->text;
        if (!in_array($name, $methods, true)) {
            continue;
        }
        $seen[] = $name;
        while (isset($tokens[$j]) && !$tokens[$j]->is(['{', ';'])) {
            ++$j;
        }
        if (!isset($tokens[$j]) || !$tokens[$j]->is('{')) {
            throw new RuntimeException("Missing method body: $name");
        }
        $tokens[$j]->text .= 'Profile::enter(substr(__METHOD__, strlen(__NAMESPACE__) + 1)); try {';
        $depth = 1;
        while ($depth && isset($tokens[++$j])) {
            $depth += (int)$tokens[$j]->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]);
            $depth -= (int)$tokens[$j]->is('}');
        }
        if ($depth) {
            throw new RuntimeException("Unbalanced method: $name");
        }
        $tokens[$j]->text = '} finally { Profile::leave(); }}';
    }
    sort($seen);
    sort($methods);
    if ($seen !== $methods) {
        throw new RuntimeException('Missing or duplicated measurement point');
    }
    return implode('', array_column($tokens, 'text'));
}

function once(string $source, string $point, string $replacement): string
{
    $source = str_replace($point, $replacement, $source, $count);
    if ($count !== 1) {
        throw new RuntimeException('Measurement site changed');
    }
    return $source;
}

const COMMON_PROBES = [
    'StateStore' => ['operationState', 'mappings', 'saveMappings', 'firewallLocked'],
    'MappingStorage' => ['read', 'writeChanges'],
    'MappingService' => ['dispatch'],
    'Snapshot' => ['local'],
    'InterfaceQuery' => ['snapshot'],
    'DynamicFollow' => ['select', 'attempt'],
    'MappingOperation' => ['execute'],
    'MappingBatch' => ['apply', 'admit'],
    'StaticAllocation' => ['plan'],
    'EndpointAllocation' => ['plan'],
    'MappingOpening' => ['open'],
    'MappingWithdrawal' => ['withdraw'],
    'MappingRecovery' => ['handoff'],
    'IncidentRecorder' => ['inspectAndContain', 'verifyLoaded'],
    'RuntimeObservation' => ['report'],
    'RuntimeHint' => ['get', 'set'],
    'OperationFacts' => ['sampleInterface', 'interfaceFacts'],
    'Reconciliation' => ['inspect', 'rebind'],
    'StaticAnchorRules' => ['reconcile'],
];

function probeSource(string $class, string $source, array $methods): string
{
    $source = instrument($source, $methods);
    if ($class === 'StateStore') {
        $point = 'return $firewall ? $operation($lock, $filter) : $operation($lock);';
        $source = once($source, $point, "Profile::enter('lock.callback'); try { $point } finally { Profile::leave(); }");
        $replace = 'MappingStorage::writeChanges($db, $state, $previous, $declarations);';
        $commit = '$db->exec(\'COMMIT\');';
        $source = once($source, "$replace\n            $commit",
            "$replace Profile::enter('sqlite.commit'); try { $commit } finally { Profile::leave(); }");
    }
    PhpToken::tokenize($source, TOKEN_PARSE);
    return $source;
}
