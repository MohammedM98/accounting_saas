<?php

namespace Tests\Support;

use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use LogicException;
use Pest\TestSuite;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\withCredentials;

/**
 * A browser: keeps the cookies the server sets, and sends the XSRF token when asked. Each request
 * starts with no guard or session left from the one before, as a new PHP process would. Tests that
 * use it keep sessions in the database and run the app as 'local' (Laravel skips CSRF under tests).
 */
final class Browser
{
    /** @var array<string, string> */
    public array $cookies = [];

    public function __construct(private string $origin) {}

    /** The frontend's origin, the one CORS and Sanctum's stateful domains allow. */
    public static function frontend(): string
    {
        return config('cors.allowed_origins')[0];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    public function send(string $method, string $uri, array $data = [], bool $xsrf = true): TestResponse
    {
        Auth::forgetGuards();
        app()->forgetInstance('auth.driver'); // the guard the sessions table reads user_id from
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        app('cookie')->flushQueuedCookies(); // a cookie queued for another browser's answer is not this one's
        $headers = ['Origin' => $this->origin, 'Accept' => 'application/json'];
        if ($xsrf && isset($this->cookies['XSRF-TOKEN'])) {
            $headers['X-XSRF-TOKEN'] = $this->cookies['XSRF-TOKEN'];
        }
        // Only this browser's cookies: the test case keeps those of an earlier call, another browser's too.
        $test = TestSuite::getInstance()->test;
        if (! $test instanceof TestCase) {
            throw new LogicException('A browser sends from inside a Laravel test.');
        }
        (fn () => $this->unencryptedCookies = [])->call($test);
        $response = withCredentials()->withUnencryptedCookies($this->cookies)
            ->flushHeaders()->withHeaders($headers)->json($method, $uri, $data);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $response;
    }

    public function from(string $origin): self
    {
        $other = new self($origin);
        $other->cookies = $this->cookies;

        return $other;
    }
}
