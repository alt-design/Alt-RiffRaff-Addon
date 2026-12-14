<?php

declare(strict_types=1);

use AltDesign\RiffRaff\Http\Controllers\AltSpamController;
use AltDesign\RiffRaff\Support\RiffRaff;
use AltDesign\RiffRaff\Support\SignInRefused;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Statamic\Facades\User;

beforeEach(function (): void {
    config([
        'alt-riffraff.api_base_url' => 'https://api.riff-raff.test',
        'alt-riffraff.api_authentication_path' => '/api/login',
        'alt-riffraff.api_evaluate_path' => '/api/evaluate',
        'alt-riffraff.api_usage_path' => '/api/usage',
        'alt-riffraff.api_key' => '',
        'alt-riffraff.api_email' => '',
        'alt-riffraff.api_password' => '',
    ]);

    Cache::flush();
});

function invokeFetchUsage(): ?array
{
    $controller = new AltSpamController;
    $method = (new ReflectionClass($controller))->getMethod('fetchUsage');

    return $method->invoke($controller);
}

it('joins base url and path', function (): void {
    expect(RiffRaff::url('api_usage_path'))
        ->toBe('https://api.riff-raff.test/api/usage');
});

it('trims trailing and leading slashes when building the url', function (): void {
    config([
        'alt-riffraff.api_base_url' => 'https://api.riff-raff.test/',
        'alt-riffraff.api_usage_path' => 'api/usage',
    ]);

    expect(RiffRaff::url('api_usage_path'))
        ->toBe('https://api.riff-raff.test/api/usage');
});

it('returns the api key as the token when one is set', function (): void {
    config(['alt-riffraff.api_key' => '17|abc123']);

    expect(RiffRaff::token())->toBe('17|abc123');
});

it('logs in when only email and password are configured', function (): void {
    config([
        'alt-riffraff.api_email' => 'me@example.test',
        'alt-riffraff.api_password' => 'secret',
    ]);

    Http::fake([
        'https://api.riff-raff.test/api/login' => Http::response(['data' => '9|fromlogin'], 200),
    ]);

    expect(RiffRaff::token())->toBe('9|fromlogin');
});

it('returns null when no credentials are configured', function (): void {
    expect(RiffRaff::token())->toBeNull();
});

it('fetches and returns the parsed usage body', function (): void {
    config(['alt-riffraff.api_key' => '17|abc123']);

    Http::fake([
        'https://api.riff-raff.test/api/usage' => Http::response([
            'plan' => ['slug' => 'starter', 'name' => 'Starter', 'is_unlimited' => false],
            'is_exempt' => false,
            'limit' => 25000,
            'used' => 1284,
            'remaining' => 23716,
            'percent_used' => 5,
            'period' => [
                'start' => '2026-05-01T00:00:00+00:00',
                'end' => '2026-05-31T23:59:59+00:00',
                'resets_at' => '2026-06-01T00:00:00+00:00',
            ],
        ], 200),
    ]);

    $usage = invokeFetchUsage();

    expect($usage['used'])->toBe(1284)
        ->and($usage['limit'])->toBe(25000)
        ->and($usage['plan']['name'])->toBe('Starter');
});

it('returns null usage when no token is available', function (): void {
    expect(invokeFetchUsage())->toBeNull();
});

it('returns null usage when the upstream call fails', function (): void {
    config(['alt-riffraff.api_key' => '17|abc123']);

    Http::fake([
        'https://api.riff-raff.test/api/usage' => Http::response('', 500),
    ]);

    expect(invokeFetchUsage())->toBeNull();
});

it('caches the usage response so repeat calls dont hit the api', function (): void {
    config(['alt-riffraff.api_key' => '17|abc123']);

    Http::fake([
        'https://api.riff-raff.test/api/usage' => Http::sequence()
            ->push(['used' => 1, 'limit' => 10, 'remaining' => 9, 'percent_used' => 10, 'plan' => ['is_unlimited' => false]], 200)
            ->push(['used' => 2, 'limit' => 10, 'remaining' => 8, 'percent_used' => 20, 'plan' => ['is_unlimited' => false]], 200),
    ]);

    expect(invokeFetchUsage()['used'])->toBe(1)
        ->and(invokeFetchUsage()['used'])->toBe(1);
});

it('returns null usage when RiffRaff cannot be reached', function (): void {
    config(['alt-riffraff.api_key' => '17|abc123']);

    Http::fake([
        'https://api.riff-raff.test/api/usage' => fn (): never => throw new ConnectionException('Connection refused'),
    ]);

    expect(invokeFetchUsage())->toBeNull();
});

it('returns null usage when the email and password login cannot reach RiffRaff', function (): void {
    config([
        'alt-riffraff.api_email' => 'me@example.test',
        'alt-riffraff.api_password' => 'secret',
    ]);

    Http::fake([
        'https://api.riff-raff.test/api/login' => fn (): never => throw new ConnectionException('Connection refused'),
    ]);

    expect(invokeFetchUsage())->toBeNull();
});

it('gives the usage request a timeout', function (): void {
    config(['alt-riffraff.api_key' => '17|abc123']);

    $timeouts = [];
    Http::fake(function (Request $request, array $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'] ?? null;

        return Http::response(['used' => 1], 200);
    });

    invokeFetchUsage();

    expect($timeouts)->toBe([RiffRaff::TIMEOUT_SECONDS]);
});

it('throws RiffRaff\'s own message when the sign in is refused', function (int $status, string $message): void {
    config([
        'alt-riffraff.api_email' => 'me@example.test',
        'alt-riffraff.api_password' => 'secret',
    ]);

    Http::fake([
        'https://api.riff-raff.test/api/login' => Http::response(['message' => $message], $status),
    ]);

    try {
        RiffRaff::token();
    } catch (SignInRefused $refusal) {
        expect($refusal->status)->toBe($status)
            ->and($refusal->getMessage())->toBe($message);

        return;
    }

    $this->fail('The refused sign in did not throw.');
})->with([
    [401, 'Invalid credentials'],
    [403, 'API access is disabled for this user'],
    [410, 'Signing in with an email and password has been retired.'],
]);

it('limits the length of a refusal message', function (): void {
    config([
        'alt-riffraff.api_email' => 'me@example.test',
        'alt-riffraff.api_password' => 'secret',
    ]);

    Http::fake([
        'https://api.riff-raff.test/api/login' => Http::response(['message' => str_repeat('a', 5000)], 403),
    ]);

    try {
        RiffRaff::token();
    } catch (SignInRefused $refusal) {
        expect($refusal->getMessage())->toBe(str_repeat('a', 300) . '...');

        return;
    }

    $this->fail('The refused sign in did not throw.');
});

it('names the status when a refused sign in carries no message', function (int $status): void {
    config([
        'alt-riffraff.api_email' => 'me@example.test',
        'alt-riffraff.api_password' => 'secret',
    ]);

    Http::fake([
        'https://api.riff-raff.test/api/login' => Http::response('<html>Gone</html>', $status),
    ]);

    expect(fn (): ?string => RiffRaff::token())
        ->toThrow(SignInRefused::class, 'RiffRaff answered with HTTP status ' . $status . '.');
})->with([401, 403, 410]);

it('treats a server error or rate limit on sign in as unreachable, not a refusal', function (int $status, array $body): void {
    config([
        'alt-riffraff.api_email' => 'me@example.test',
        'alt-riffraff.api_password' => 'secret',
    ]);

    Http::fake([
        'https://api.riff-raff.test/api/login' => Http::response($body, $status),
    ]);

    expect(fn (): ?string => RiffRaff::token())->toThrow(ConnectionException::class);
})->with([
    'bad gateway' => [502, []],
    'server error with a message' => [500, ['message' => 'Server Error']],
    'rate limited' => [429, ['message' => 'Too Many Attempts.']],
]);

it('treats a client error with a message as a refusal', function (): void {
    config([
        'alt-riffraff.api_email' => 'me@example.test',
        'alt-riffraff.api_password' => 'secret',
    ]);

    Http::fake([
        'https://api.riff-raff.test/api/login' => Http::response(['message' => 'The email field is required.'], 422),
    ]);

    expect(fn (): ?string => RiffRaff::token())->toThrow(SignInRefused::class, 'The email field is required.');
});

it('returns null usage when the sign in is refused', function (): void {
    config([
        'alt-riffraff.api_email' => 'me@example.test',
        'alt-riffraff.api_password' => 'secret',
    ]);

    Http::fake([
        'https://api.riff-raff.test/api/login' => Http::response(['message' => 'Invalid credentials'], 401),
    ]);

    expect(invokeFetchUsage())->toBeNull();
});

it('shows the sign in refusal on the held submissions page', function (): void {
    config([
        'alt-riffraff.api_email' => 'me@example.test',
        'alt-riffraff.api_password' => 'secret',
    ]);

    Http::fake([
        'https://api.riff-raff.test/api/login' => Http::response(['message' => 'API access is disabled for this user'], 403),
    ]);

    $this->actingAs(User::make()->makeSuper()->save())
        ->get(cp_route('riffraff.index'))
        ->assertOk()
        ->assertSee('RiffRaff refused to sign this site in')
        ->assertSee('API access is disabled for this user');
});

it('shows the deprecation warning on the held submissions page while an email and password are set', function (): void {
    config([
        'alt-riffraff.api_email' => 'me@example.test',
        'alt-riffraff.api_password' => 'secret',
    ]);

    Http::fake([
        'https://api.riff-raff.test/api/login' => Http::response(['data' => '9|fromlogin'], 200),
        'https://api.riff-raff.test/api/usage' => Http::response(['used' => 1]),
    ]);

    $this->actingAs(User::make()->makeSuper()->save())
        ->get(cp_route('riffraff.index'))
        ->assertOk()
        ->assertSee('is deprecated', false)
        ->assertSee('php please riffraff:connect', false)
        ->assertDontSee('secret');
});

it('shows no warning on the held submissions page when a key is used', function (): void {
    config(['alt-riffraff.api_key' => '17|abc123']);

    Http::fake(['https://api.riff-raff.test/api/usage' => Http::response(['used' => 1])]);

    $this->actingAs(User::make()->makeSuper()->save())
        ->get(cp_route('riffraff.index'))
        ->assertOk()
        ->assertDontSee('is deprecated', false)
        ->assertDontSee('refused to sign this site in');
});

it('still renders the held submissions page when RiffRaff cannot be reached', function (): void {
    config(['alt-riffraff.api_key' => '17|abc123']);

    Http::fake([
        'https://api.riff-raff.test/api/usage' => fn (): never => throw new ConnectionException('Connection refused'),
    ]);

    $this->actingAs(User::make()->makeSuper()->save())
        ->get(cp_route('riffraff.index'))
        ->assertOk();
});
