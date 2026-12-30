<?php

// Run in the demo application's directory after a production Composer install.
use Composer\InstalledVersions;
use Escalated\Laravel\Exceptions\SsoException;
use Escalated\Laravel\Services\SsoService;
use Illuminate\Contracts\Console\Kernel;
use OneLogin\Saml2\Response;

$loader = require getcwd().'/vendor/autoload.php';

$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Keep unhandled errors fatal in this standalone process.
restore_exception_handler();
$sso = $app->make(SsoService::class);

function checkHost(bool $condition, string $reason): void
{
    if (! $condition) {
        throw new RuntimeException($reason);
    }
}

$installed = $argv[1] === 'explicit';
checkHost($app->routesAreCached(), 'Expected a cached route table');
checkHost($app['router']->has('escalated.sso.login'), 'Missing login route');
checkHost(! InstalledVersions::isInstalled('pestphp/pest'), 'Unexpected development dependencies');
checkHost(InstalledVersions::isInstalled('onelogin/php-saml') === $installed, 'Unexpected toolkit installation');
checkHost(str_starts_with(InstalledVersions::getVersion('phpseclib/phpseclib'), $argv[2].'.'), 'Unexpected phpseclib major');

if ($installed) {
    // Simulate a partially deployed toolkit before the real class is autoloaded.
    $partial = static function (string $class) {
        if ($class === Response::class) {
            throw new RuntimeException('Missing response class');
        }
    };
    spl_autoload_register($partial, true, true);
    checkHost(! $sso->samlAvailable(), 'An incomplete toolkit was accepted');
    spl_autoload_unregister($partial);

    checkHost($sso->samlAvailable(), 'Explicit SAML installation is unavailable');
    // Composer consults registered vendor directories before reloaded data.
    $metadata = InstalledVersions::getRawData();
    $loader->unregister();
    try {
        foreach (['4.2.0.0', '5.0.0.0'] as $version) {
            $altered = $metadata;
            $altered['versions']['onelogin/php-saml']['version'] = $version;
            InstalledVersions::reload($altered);
            checkHost(InstalledVersions::getVersion('onelogin/php-saml') === $version, 'Test metadata failed to load');
            checkHost(! $sso->samlAvailable(), 'Incompatible toolkit accepted');
        }
    } finally {
        InstalledVersions::reload($metadata);
        $loader->register();
    }
    checkHost($sso->samlAvailable(), 'Restored toolkit is unavailable');
} else {
    checkHost(! $sso->samlAvailable(), 'SAML unexpectedly available');
    foreach (['samlLoginUrl', 'samlMetadata', 'validateSamlResponse', 'samlRequestId'] as $method) {
        try {
            in_array($method, ['validateSamlResponse', 'samlRequestId'], true) ? $sso->$method(base64_encode('<Response/>')) : $sso->$method();
            throw new RuntimeException('Unexpected SAML success');
        } catch (SsoException $e) {
            checkHost($e->getMessage() === SsoService::SAML_INSTALL, 'Unexpected SAML error');
        }
    }
}

echo "Production host passed for phpseclib $argv[2] ($argv[1]).\n";
