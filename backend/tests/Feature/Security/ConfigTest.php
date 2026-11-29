<?php

use Symfony\Component\Process\Process;

/*
| SB-12: secrets live only in the environment, and production never runs in debug.
*/

it('SB-12 runs with debug off in production', function (string $env) {
    // A fresh PHP process boots the app as a server would, with APP_DEBUG left on by mistake,
    // and never reads a cached config.
    $boot = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        echo json_encode(['env' => app()->environment(), 'debug' => config('app.debug')]);
        PHP;

    $process = new Process([PHP_BINARY, '-r', $boot], base_path(), [
        'APP_ENV' => $env,
        'APP_DEBUG' => 'true',
        'APP_CONFIG_CACHE' => sys_get_temp_dir().'/no-such-config-cache.php',
    ]);
    $process->mustRun();

    expect(json_decode($process->getOutput(), true))->toBe(['env' => $env, 'debug' => false]);
})->with(['production', 'Production', 'staging']);

it('SB-12 .env.example holds no secret value', function () {
    $lines = file(base_path('.env.example'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $secrets = [];

    foreach ($lines as $line) {
        if (str_starts_with(ltrim($line), '#') || ! str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        $value = trim($value, '"\'');
        $secretKey = preg_match('/KEY|SECRET|PASSWORD|TOKEN|PASS$/', $key) === 1 && ! in_array($value, ['', 'null'], true);
        $urlWithPassword = preg_match('#://[^/\s:@]*:[^/\s@]+@#', $value) === 1;
        if ($secretKey || $urlWithPassword) {
            $secrets[] = $key;
        }
    }

    expect($secrets)->toBe([]);
});
