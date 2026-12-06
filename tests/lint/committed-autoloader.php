<?php
/**
 * Static gate: the committed Composer autoloader must not reference dev packages.
 *
 * vendor/composer/ is committed so a git checkout can be activated without
 * running Composer. A dev install (`composer install`, which build.sh also runs
 * at the end to restore the dev tools) regenerates those files with PHPStan's
 * bootstrap in `$files`, and Composer requires every `$files` entry on load.
 * Committed that way, a fresh clone fatals before any plugin code runs (#436),
 * because the dev packages themselves are not committed.
 *
 * Locally the working copy legitimately holds the dev version after a dev
 * install, so this reads the version staged in git, which is what a commit
 * would record. Without git it reads the working copy.
 *
 * Fix a failure with: composer dump-autoload --no-dev -o
 * then stage vendor/composer/ and run `composer install` again for the dev tools.
 */

$root = is_dir(__DIR__ . '/../../app') ? dirname(__DIR__, 2) : getcwd();
if (isset($argv[1]) && $argv[1] !== '') {
    $root = rtrim($argv[1], '/');
}

$files = [
    'vendor/composer/autoload_static.php',
    'vendor/composer/autoload_real.php',
    'vendor/composer/autoload_psr4.php',
    'vendor/composer/autoload_classmap.php',
];

// Packages that only a dev install puts in the autoloader.
$devMarkers = ['phpstan/', 'szepeviktor', 'SzepeViktor', 'php-stubs/'];

$read = function ($path) use ($root) {
    $staged = null;
    if (is_dir($root . '/.git') || is_file($root . '/.git')) {
        $staged = shell_exec('git -C ' . escapeshellarg($root) . ' show ' . escapeshellarg(':' . $path) . ' 2>/dev/null');
    }
    if (is_string($staged) && $staged !== '') {
        return [$staged, 'staged'];
    }
    return [is_readable($root . '/' . $path) ? (string) file_get_contents($root . '/' . $path) : null, 'working copy'];
};

$problems = [];
$source = '';

foreach ($files as $path) {
    list($contents, $source) = $read($path);

    if ($contents === null) {
        $problems[] = "{$path} is missing";
        continue;
    }

    foreach ($devMarkers as $marker) {
        if (strpos($contents, $marker) !== false) {
            $problems[] = "{$path} references the dev package path \"{$marker}\"";
        }
    }

    if (preg_match('/public static \$files\s*=/', $contents) || strpos($contents, '$filesToLoad') !== false) {
        $problems[] = "{$path} requires files on load (\$files), which only dev packages add here";
    }
}

echo "committed-autoloader: checked " . count($files) . " files ({$source})\n";

if ($problems) {
    echo "\nFAIL — the committed autoloader was generated with dev dependencies:\n";
    foreach ($problems as $problem) {
        echo "        {$problem}\n";
    }
    echo "        Regenerate with `composer dump-autoload --no-dev -o`, stage vendor/composer/,\n";
    echo "        then run `composer install` to get the dev tools back.\n";
    exit(1);
}

echo "OK — the committed autoloader holds no dev dependencies.\n";
exit(0);
