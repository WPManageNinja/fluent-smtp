<?php
/**
 * PHP-Scoper configuration file.
 *
 * @package   Google\Site_Kit
 * @copyright 2021 Google LLC
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache License 2.0
 * @link      https://sitekit.withgoogle.com
 */

use Symfony\Component\Finder\Finder;

// NOTE: build/vendor carries hand patches that a rebuild (composer install /
// update here) overwrites. Re-apply them, or bump to a release that has them:
// - guzzlehttp/guzzle and monolog/monolog: guard every curl_close() call with
//   PHP_VERSION_ID < 80000 (deprecated in PHP 8.5). Guzzle >= 7.10 ships this.
// tests/integration/guzzle-curl-close.php fails if a curl_close() is unguarded.

// Google API services to include classes for.
$google_services = implode(
    '|',
    array(
        'Gmail'
    )
);

return array(
    'prefix'                     => 'FluentSmtpLib',
    'finders'                    => array(

        // General dependencies, except Google API services.
        Finder::create()
            ->files()
            ->ignoreVCS( true )
            ->notName( '/LICENSE|.*\\.md|.*\\.dist|Makefile|composer\\.(json|lock)/' )
            ->exclude(
                array(
                    'doc',
                    'test',
                    'test_old',
                    'tests',
                    'Tests',
                    'vendor-bin',
                )
            )
            ->path( '#^firebase/php-jwt#' )
            ->path( '#^google/apiclient/#' )
            ->path( '#^google/auth/#' )
            ->path( '#^guzzlehttp/#' )
            ->path( '#^monolog/#' )
            ->path( '#^phpseclib/phpseclib/phpseclib/#' )
            ->path( '#^psr/#' )
            ->path( '#^ralouphie/#' )
            ->path( '#^react/#' )
            ->path( '#^symfony/#' )
            ->path( '#^true/#' )
            ->in( 'vendor' ),

        // Google API service infrastructure classes.
        Finder::create()
            ->files()
            ->ignoreVCS( true )
            ->notName( '/LICENSE|.*\\.md|.*\\.dist|Makefile|composer\\.json|composer\\.lock/' )
            ->exclude(
                array(
                    'doc',
                    'test',
                    'test_old',
                    'tests',
                    'Tests',
                    'vendor-bin',
                )
            )
            ->path( "#^google/apiclient-services/src/($google_services)/#" )
            ->in( 'vendor' ),

        // Google API service entry classes.
        Finder::create()
            ->files()
            ->ignoreVCS( true )
            ->name( "#^($google_services)\.php$#" )
            ->depth( '== 0' )
            ->in( 'vendor/google/apiclient-services/src' ),
        Finder::create()
            ->files()
            ->ignoreVCS( true )
            ->name( '#^autoload.php$#' )
            ->depth( '== 0' )
            ->in( 'vendor/google/apiclient-services' ),
    ),
    'files-whitelist'            => array(
        // This dependency is a global function which should remain global.
        'vendor/ralouphie/getallheaders/src/getallheaders.php',
    ),
    'patchers'                   => array(
        function ( $file_path, $prefix, $contents ) {
            // Avoid prefixing the `static` keyword in some places.
            $contents = str_replace( "\\$prefix\\static", 'static', $contents );

            if ( preg_match( '#google/apiclient/src/Google/Http/REST\.php$#', $file_path ) ) {
                $contents = str_replace( "\\$prefix\\intVal", '\\intval', $contents );
            }
            if ( false !== strpos( $file_path, 'vendor/google/apiclient/' ) || false !== strpos( $file_path, 'vendor/google/auth/' ) ) {
                // Use modified prefix just for this patch.
                $s_prefix = str_replace( '\\', '\\\\', $prefix );
                $contents = str_replace( "'\\\\GuzzleHttp\\\\ClientInterface", "'\\\\" . $s_prefix . '\\\\GuzzleHttp\\\\ClientInterface', $contents );
                $contents = str_replace( '"\\\\GuzzleHttp\\\\ClientInterface', '"\\\\' . $s_prefix . '\\\\GuzzleHttp\\\\ClientInterface', $contents );
                $contents = str_replace( "'GuzzleHttp\\\\ClientInterface", "'" . $s_prefix . '\\\\GuzzleHttp\\\\ClientInterface', $contents );
                $contents = str_replace( '"GuzzleHttp\\\\ClientInterface', '"' . $s_prefix . '\\\\GuzzleHttp\\\\ClientInterface', $contents );
            }
            if ( false !== strpos( $file_path, 'vendor/google/apiclient/' ) ) {
                $contents = str_replace( "'Google_", "'" . $prefix . '\Google_', $contents );
                $contents = str_replace( '"Google_', '"' . $prefix . '\Google_', $contents );
            }

            // Keep the PHP 8.4 and 8.5 fixes on versions that still support PHP 7.4.
            if ( preg_match( '#(?:^|/)firebase/php-jwt/src/(?:JWT|JWK|CachedKeySet)\.php$#', $file_path ) ) {
                $contents = strtr( $contents, array(
                    ' \stdClass &$headers = null' => ' ?\stdClass &$headers = null',
                    ' string $keyId = null'       => ' ?string $keyId = null',
                    ' array $head = null'          => ' ?array $head = null',
                    ' string $defaultAlg = null'   => ' ?string $defaultAlg = null',
                    ' int $expiresAfter = null'    => ' ?int $expiresAfter = null',
                ) );
            }

            if ( preg_match( '#(?:^|/)monolog/monolog/src/Monolog/Processor/(?:Git|Mercurial)Processor\.php$#', $file_path ) ) {
                $contents = strtr( $contents, array(
                    '`git branch -v --no-abbrev`' => "\\shell_exec('git branch -v --no-abbrev')",
                    '`hg id -nb`'                => "(string) \\shell_exec('hg id -nb')",
                ) );
            }

            if ( false !== strpos( $file_path, 'phpseclib' ) ) {
                // Use modified prefix just for this patch.
                $s_prefix = str_replace( '\\', '\\\\', $prefix );
                $contents = str_replace( "'phpseclib3\\\\", "'\\\\" . $s_prefix . '\\\\phpseclib3\\\\', $contents );
                $contents = str_replace( "'\\\\phpseclib3", "'\\\\" . $s_prefix . '\\\\phpseclib3', $contents );
            }

            if (
                // Bootstrap files polyfill global functions using namespaced implementations.
                preg_match( '#vendor/symfony/polyfill-.*/bootstrap\.php$#', $file_path )
                // The classes under Resources/stubs polyfill classes in the global namespace loaded via classmap.
                || preg_match( '#vendor/symfony/polyfill-.*/Resources/stubs/.*\.php$#', $file_path )
            ) {
                $contents = str_replace( "namespace $prefix;", "/* namespace $prefix intentionally removed */", $contents );
            }
            return $contents;
        },
    ),
    'whitelist'                  => array(),
    'whitelist-global-constants' => false,
    'whitelist-global-classes'   => false,
    'whitelist-global-functions' => false,
);
