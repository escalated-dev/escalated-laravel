<?php

// Run in the demo application's directory after a production Composer install.
use Composer\InstalledVersions;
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

checkHost($app->routesAreCached(), 'Expected a cached route table');
checkHost($app['router']->has('escalated.sso.login'), 'Missing login route');
checkHost(! InstalledVersions::isInstalled('pestphp/pest'), 'Unexpected development dependencies');
// Escalated requires the toolkit, so an update keeps or restores it whether or not the host lists it.
checkHost(InstalledVersions::isInstalled('onelogin/php-saml'), 'SAML toolkit missing after the upgrade');

// Simulate a partially deployed toolkit before the real class is autoloaded.
$partial = static function (string $class) {
    if ($class === Response::class) {
        throw new RuntimeException('Missing response class');
    }
};
spl_autoload_register($partial, true, true);
checkHost(! $sso->samlAvailable(), 'An incomplete toolkit was accepted');
spl_autoload_unregister($partial);

checkHost($sso->samlAvailable(), 'SAML toolkit is unavailable');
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

echo "Production upgrade from $argv[2] passed ($argv[1] SAML).\n";
