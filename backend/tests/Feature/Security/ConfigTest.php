<?php

use Symfony\Component\Process\Process;

/*
| SB-12: secrets live only in the environment, and production never runs in debug. SB-06, the part
| PK-00's config holds: on a server the session cookie is Secure even if its .env forgets to say so.
*/

/**
 * The config a server would boot with: a fresh PHP process with $env, never a cached config.
 *
 * @param  array<string, string|false>  $env  false leaves a variable unset
 * @param  list<string>  $keys
 * @return array<string, mixed>
 */
function bootedConfig(array $env, array $keys): array
{
    $boot = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $keys = explode(',', $argv[1]);
        echo json_encode(['env' => app()->environment()] + array_combine($keys, array_map(config(...), $keys)));
        PHP;

    $process = new Process([PHP_BINARY, '-r', $boot, implode(',', $keys)], base_path(),
        $env + ['APP_CONFIG_CACHE' => sys_get_temp_dir().'/no-such-config-cache.php']);
    $process->mustRun();

    return json_decode($process->getOutput(), true);
}

it('SB-12 runs with debug off in production', function (string $env) {
    // APP_DEBUG left on by mistake.
    expect(bootedConfig(['APP_ENV' => $env, 'APP_DEBUG' => 'true'], ['app.debug']))
        ->toBe(['env' => $env, 'app.debug' => false]);
})->with(['production', 'Production', 'staging']);

it('SB-06 the session cookie is HttpOnly, Secure and SameSite=Lax on a server', function (string $env, string|false $secure) {
    // SESSION_SECURE_COOKIE forgotten in the server's .env, or left blank: the cookie is still Secure.
    expect(bootedConfig(
        ['APP_ENV' => $env, 'SESSION_SECURE_COOKIE' => $secure, 'SESSION_HTTP_ONLY' => false, 'SESSION_SAME_SITE' => false],
        ['session.secure', 'session.http_only', 'session.same_site'],
    ))->toBe(['env' => $env, 'session.secure' => true, 'session.http_only' => true, 'session.same_site' => 'lax']);
})->with([
    'production, unset' => ['production', false],
    'production, blank' => ['production', ''],
    'staging, unset' => ['staging', false],
]);

it('SB-06 a server over plain http, the stack, turns Secure off only by saying so', function () {
    expect(bootedConfig(['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => 'false'], ['session.secure']))
        ->toBe(['env' => 'production', 'session.secure' => false]);
});

it('SB-06 CORS and Sanctum trust only the frontend origin from the environment', function (array $env, string $origin, string $domain) {
    expect(bootedConfig($env + ['APP_ENV' => 'production', 'SANCTUM_STATEFUL_DOMAINS' => false],
        ['cors.allowed_origins', 'cors.allowed_origins_patterns', 'cors.supports_credentials', 'sanctum.stateful']))
        ->toBe(['env' => 'production', 'cors.allowed_origins' => [$origin], 'cors.allowed_origins_patterns' => [],
            'cors.supports_credentials' => true, 'sanctum.stateful' => [$domain]]);
})->with([
    'FRONTEND_URL' => [['APP_URL' => 'https://api.alamal.ps', 'FRONTEND_URL' => 'https://app.alamal.ps'], 'https://app.alamal.ps', 'app.alamal.ps'],
    'APP_URL without it, with a port' => [['APP_URL' => 'http://127.0.0.1:8080', 'FRONTEND_URL' => false], 'http://127.0.0.1:8080', '127.0.0.1:8080'],
    'FRONTEND_URL left blank, APP_URL with a slash' => [['APP_URL' => 'https://alamal.ps/', 'FRONTEND_URL' => ''], 'https://alamal.ps', 'alamal.ps'],
]);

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
