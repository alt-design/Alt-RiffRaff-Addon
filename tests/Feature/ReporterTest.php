<?php

declare(strict_types=1);

use AltDesign\RiffRaff\Reports\Reporter;
use AltDesign\RiffRaff\Reports\Verdict;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const REPORT_URL = 'https://api.riff-raff.test/api/report';

beforeEach(function (): void {
    config([
        'alt-riffraff.api_base_url' => 'https://api.riff-raff.test',
        'alt-riffraff.api_authentication_path' => '/api/login',
        'alt-riffraff.api_key' => '17|abc123',
        'alt-riffraff.api_email' => '',
        'alt-riffraff.api_password' => '',
    ]);
});

it('reports a verdict with the evaluation id and the content, as JSON with the bearer token', function (Verdict $verdict): void {
    Http::fake([REPORT_URL => Http::response(['evaluation' => 'recorded', 'shared_learning' => 'stored'])]);

    Reporter::report($verdict, 42, ' Buy cheap watches now');

    Http::assertSent(fn (Request $request): bool => $request->url() === REPORT_URL
        && $request->method() === 'POST'
        && $request->isJson()
        && $request->hasHeader('Authorization', 'Bearer 17|abc123')
        && $request->data() === [
            'type' => $verdict->value,
            'evaluation_id' => 42,
            'content' => ' Buy cheap watches now',
        ]);
})->with([
    'spam' => [Verdict::Spam],
    'not spam' => [Verdict::NotSpam],
]);

it('reports with the content alone when there is no evaluation id', function (): void {
    Http::fake([REPORT_URL => Http::response(['evaluation' => null, 'shared_learning' => 'stored'])]);

    $result = Reporter::report(Verdict::Spam, null, 'Buy cheap watches now');

    Http::assertSent(fn (Request $request): bool => $request->data() === ['type' => 'spam', 'content' => 'Buy cheap watches now']);
    expect($result->reported)->toBeTrue()
        ->and($result->summary)->toBe('The message was added to shared learning.');
});

it('reports with the id alone when the submission has no text', function (): void {
    Http::fake([REPORT_URL => Http::response(['evaluation' => 'recorded', 'shared_learning' => 'no_content'])]);

    Reporter::report(Verdict::NotSpam, 9, '   ');

    Http::assertSent(fn (Request $request): bool => $request->data() === ['type' => 'not_spam', 'evaluation_id' => 9]);
});

it('sends nothing when there is neither an id nor any text', function (): void {
    Http::fake();

    $result = Reporter::report(Verdict::Spam, null, '  ');

    Http::assertNothingSent();
    expect($result->reported)->toBeFalse()
        ->and($result->summary)->toContain('nothing to report');
});

it('cuts the content to the 20000 characters RiffRaff accepts', function (): void {
    Http::fake([REPORT_URL => Http::response(['evaluation' => 'recorded', 'shared_learning' => 'stored'])]);

    Reporter::report(Verdict::Spam, 1, str_repeat('é', 25000));

    Http::assertSent(fn (Request $request): bool => mb_strlen($request['content']) === 20000);
});

it('keeps the sender out of the URL and headers', function (): void {
    Http::fake([REPORT_URL => Http::response(['evaluation' => 'recorded', 'shared_learning' => 'stored'])]);

    Reporter::report(Verdict::Spam, 1, 'jane@example.com wrote this');

    Http::assertSent(fn (Request $request): bool => ! str_contains($request->url(), 'jane')
        && collect($request->headers())->flatten()->every(fn (string $value): bool => ! str_contains($value, 'jane')));
});

it('puts the outcome in plain words', function (?string $evaluation, string $sharedLearning, string $expected): void {
    Http::fake([REPORT_URL => Http::response(['evaluation' => $evaluation, 'shared_learning' => $sharedLearning])]);

    $result = Reporter::report(Verdict::Spam, 3, 'Some message');

    expect($result->reported)->toBeTrue()
        ->and($result->summary)->toBe($expected);
})->with([
    'recorded and stored' => ['recorded', 'stored', 'RiffRaff has recorded your report. The message was added to shared learning.'],
    'recorded and removed' => ['recorded', 'removed', 'RiffRaff has recorded your report. The message was removed from shared learning.'],
    'matches the verdict' => ['matches_verdict', 'duplicate', 'RiffRaff already agreed, so nothing was changed. The message was already in shared learning.'],
    'already reported' => ['already_reported', 'stored', 'This had already been reported. The message was added to shared learning.'],
    'too short' => ['recorded', 'too_short', 'RiffRaff has recorded your report. The message was too short for shared learning, so it was not added.'],
    'limit reached' => ['recorded', 'limit_reached', 'RiffRaff has recorded your report. Shared learning has reached its limit, so the message was not added.'],
    'no content' => ['recorded', 'no_content', 'RiffRaff has recorded your report. No message was sent, so shared learning was not changed.'],
    'shared learning off' => ['recorded', 'off', 'RiffRaff has recorded your report. Shared learning is turned off for your team, so the message was not kept.'],
    'no evaluation' => [null, 'stored', 'The message was added to shared learning.'],
]);

it('accepts a reply it does not recognise without repeating it', function (): void {
    Http::fake([REPORT_URL => Http::response(['evaluation' => 'something_new', 'shared_learning' => ['unexpected']])]);

    $result = Reporter::report(Verdict::Spam, 3, 'Some message');

    expect($result->reported)->toBeTrue()
        ->and($result->summary)->toBe('RiffRaff accepted the report.');
});

it('says when RiffRaff does not know the evaluation id', function (): void {
    Http::fake([REPORT_URL => Http::response(['message' => 'Not found'], 404)]);

    $result = Reporter::report(Verdict::Spam, 999, 'Some message');

    expect($result->reported)->toBeFalse()
        ->and($result->summary)->toBe('RiffRaff could not find the check this submission came from, so nothing was recorded. It may belong to another team.');
});

it('explains each refusal', function (int $status, array $body, string $expected): void {
    Http::fake([REPORT_URL => Http::response($body, $status)]);

    $result = Reporter::report(Verdict::Spam, 3, 'Some message');

    expect($result->reported)->toBeFalse()
        ->and($result->summary)->toBe($expected);
})->with([
    'unauthenticated' => [401, ['message' => 'Unauthenticated.'], 'RiffRaff does not accept this site\'s key. Run php please riffraff:status to check it.'],
    'invalid' => [422, ['message' => 'The content field must not be greater than 20000 characters.'], 'RiffRaff did not accept the report. The content field must not be greater than 20000 characters.'],
    'rate limited' => [429, ['message' => 'Too Many Attempts.'], 'RiffRaff limits reports to 30 a minute. Try again shortly.'],
    'server error' => [500, [], 'RiffRaff answered with HTTP status 500.'],
]);

it('says when RiffRaff cannot be reached', function (): void {
    Http::fake([REPORT_URL => Http::failedConnection()]);

    $result = Reporter::report(Verdict::Spam, 3, 'Some message');

    expect($result->reported)->toBeFalse()
        ->and($result->summary)->toBe('RiffRaff could not be reached, so the report was not sent. Try again in a moment.');
});

it('says when the site is not connected, without contacting RiffRaff', function (): void {
    config(['alt-riffraff.api_key' => '']);
    Http::fake();

    $result = Reporter::report(Verdict::Spam, 3, 'Some message');

    Http::assertNothingSent();
    expect($result->reported)->toBeFalse()
        ->and($result->summary)->toContain('php please riffraff:connect');
});

it('shows RiffRaff\'s message when signing in is refused', function (): void {
    config(['alt-riffraff.api_key' => '', 'alt-riffraff.api_email' => 'site@example.test', 'alt-riffraff.api_password' => 'secret-password']);
    Http::fake(['https://api.riff-raff.test/api/login' => Http::response(['message' => 'Signing in with an email and password has been retired.'], 410)]);

    $result = Reporter::report(Verdict::Spam, 3, 'Some message');

    expect($result->reported)->toBeFalse()
        ->and($result->summary)->toBe('RiffRaff refused to sign this site in. RiffRaff said: Signing in with an email and password has been retired.');
    Http::assertNotSent(fn (Request $request): bool => $request->url() === REPORT_URL);
});

it('uses the report path from the config file', function (): void {
    Http::fake(['https://api.riff-raff.test/custom/report' => Http::response(['evaluation' => 'recorded', 'shared_learning' => 'stored'])]);
    config(['alt-riffraff.api_report_path' => '/custom/report']);

    Reporter::report(Verdict::Spam, 3, 'Some message');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.riff-raff.test/custom/report');
});

it('falls back to the default report path when a published config file has none', function (): void {
    Http::fake([REPORT_URL => Http::response(['evaluation' => 'recorded', 'shared_learning' => 'stored'])]);
    $config = config('alt-riffraff');
    unset($config['api_report_path']);
    config(['alt-riffraff' => $config]);

    Reporter::report(Verdict::Spam, 3, 'Some message');

    Http::assertSent(fn (Request $request): bool => $request->url() === REPORT_URL);
});
