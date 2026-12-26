<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/simulation.php';

// Same contract as the real reader in p3/review-anchor.php.
StaticAnchor::$foreign = true;
StaticAnchor::$missingHooksAt = 1;
try {
    StaticAnchor::read([]);
    verify(false, 'Normal read needs hooks');
} catch (PfUnavailable) {
}
StaticAnchor::$missingHooksAt = 1;
$pf = StaticAnchor::read([], true);
verify(!$pf['hooks'] && !$pf['removable'] && !$pf['complete']);
