<?php

namespace Clemon\ExternalNat;

// Standalone CLI and syshooks only. MVC uses the platform's own loader.
spl_autoload_register(static function (string $class): void {
    $prefix = __NAMESPACE__ . '\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $name = substr($class, strlen($prefix));
    if (preg_match('/^[A-Z][A-Za-z0-9]*$/D', $name) && is_file(__DIR__ . "/$name.php")) {
        require_once __DIR__ . "/$name.php";
    }
});
