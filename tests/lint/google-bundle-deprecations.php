<?php

$classes = [
    \FluentSmtpLib\Firebase\JWT\JWT::class,
    \FluentSmtpLib\Firebase\JWT\JWK::class,
    \FluentSmtpLib\Firebase\JWT\CachedKeySet::class,
    \FluentSmtpLib\Monolog\Processor\GitProcessor::class,
    \FluentSmtpLib\Monolog\Processor\MercurialProcessor::class,
];

$deprecations = [];
set_error_handler(function ($severity, $message) use (&$deprecations) {
    $deprecations[] = $message;
    return true;
}, E_DEPRECATED);

try {
    require dirname(__DIR__, 2) . '/includes/libs/google-api-client/build/vendor/autoload.php';

    foreach ($classes as $class) {
        // Autoloading compiles the file without running a processor or handling tokens.
        if (!class_exists($class)) {
            throw new RuntimeException('Unable to load ' . $class);
        }
    }
} finally {
    restore_error_handler();
}

if ($deprecations) {
    fwrite(STDERR, implode(PHP_EOL, $deprecations) . PHP_EOL);
    exit(1);
}

echo 'Bundled PHP-JWT and Monolog classes load without deprecations.' . PHP_EOL;
