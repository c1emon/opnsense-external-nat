<?php
namespace Clemon\ExternalNat;

// One profile per fresh disk. Reuse the existing account, TLS and empty-state checks.
require __DIR__ . '/lb-policy.php';
const M4A6_LB = true;
require __DIR__ . '/../m4a5/lb.php';
