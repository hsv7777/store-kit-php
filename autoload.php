<?php

// Sans Composer : `require __DIR__ . '/store-kit-php/autoload.php';`

// Composer refuse l'installation sans l'extension `sodium` ; sans Composer, on
// s'arrête ici avec un message clair plutôt qu'à la première signature.
if (!extension_loaded('sodium')) {
    throw new \RuntimeException('Module KrossKomm : l\'extension PHP « sodium » est requise. Activez-la (php -m doit la lister).');
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'KrossKomm\\StoreKit\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/src/' . substr($class, strlen($prefix)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
