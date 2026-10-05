<?php

// This suite mutates rows and files. It must never boot the configured site by
// accident: require both the opt-in and an explicitly named disposable DB.
if (getenv('HB_AUTO_PRUNE_INTEGRATION') !== '1')
{
    throw new RuntimeException('Set HB_AUTO_PRUNE_INTEGRATION=1 for disposable database integration tests.');
}
$acknowledgedDatabase = (string)getenv('HB_AUTO_PRUNE_TEST_DB');
if (!in_array($acknowledgedDatabase, ['xf_prune_review', 'xf_prune_review2', 'xf_prune_review3', 'xf2_pseudonym_20261004_runtime'], true))
{
    throw new RuntimeException('HB_AUTO_PRUNE_TEST_DB must name an allowlisted disposable test database.');
}

$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
$xfRoot = getenv('XF_ROOT') ?: dirname(__DIR__, 5);
require_once $xfRoot . '/src/XF.php';
\XF::start($xfRoot);
\XF::setupApp('XF\\Cli\\App');
$actualDatabase = (string)\XF::db()->fetchOne('SELECT DATABASE()');
if ($actualDatabase !== $acknowledgedDatabase)
{
    throw new RuntimeException('HB_AUTO_PRUNE_TEST_DB must exactly acknowledge the current disposable database: ' . $actualDatabase);
}

$addonRoot = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($addonRoot): void
{
    $prefix = 'USIPS\\NCMEC\\Tests\\';
    if (strncmp($class, $prefix, strlen($prefix)) === 0)
    {
        $path = $addonRoot . '/tests/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path))
        {
            require_once $path;
        }
    }
});
require_once __DIR__ . '/Integration/RuntimeTestCase.php';
