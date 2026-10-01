<?php

// Preservation tests use an in-memory SQLite database and do not boot XF or
// connect to a configured development or production database.
$addonRoot = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($addonRoot): void
{
    $prefix = 'USIPS\\NCMEC\\';
    if (strncmp($class, $prefix, strlen($prefix)) === 0)
    {
        $path = $addonRoot . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path))
        {
            require_once $path;
        }
    }
});
