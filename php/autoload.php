<?php

declare(strict_types=1);

/*
 * Autoloader for use without Composer (WordPress plugins, plain PHP). With
 * Composer, use vendor/autoload.php instead.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'TaxID\\Etims\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
