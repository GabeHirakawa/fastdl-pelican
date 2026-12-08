<?php

// Standalone bootstrap for the framework-free unit tests in tests/Unit.
// Run from the panel root: vendor/bin/phpunit -c plugins/fastdl/phpunit.xml

$autoloaders = [
    __DIR__ . '/../../../vendor/autoload.php', // installed as <panel>/plugins/fastdl
    __DIR__ . '/../vendor/autoload.php',
    getenv('FASTDL_AUTOLOAD') ?: '',
];

foreach ($autoloaders as $autoload) {
    if ($autoload !== '' && is_file($autoload)) {
        require_once $autoload;
        break;
    }
}

spl_autoload_register(function (string $class): void {
    $prefix = 'GabeHirakawa\\Fastdl\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    foreach ([__DIR__ . '/../src/', __DIR__ . '/'] as $base) {
        $file = $base . preg_replace('#^Tests/#', '', $relative) . '.php';
        if (is_file($file)) {
            require_once $file;

            return;
        }
    }
});

// The config file calls Laravel's env() helper, which is missing without the panel.
if (!function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        $value = getenv($key);

        return $value === false ? $default : $value;
    }
}
