<?php

declare(strict_types=1);

use AltDesign\RiffRaff\Listeners\FormSubmittedListener;
use AltDesign\RiffRaff\Support\EvaluationRecord;
use AltDesign\RiffRaff\Support\RiffRaff;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as IncomingRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Contracts\Forms\Submission as SubmissionContract;
use Statamic\Events\FormSubmitted;
use Statamic\Facades\Addon;
use Statamic\Facades\Form as RealForm;
use Statamic\Facades\YAML;
use Statamic\Fields\Blueprint;
use Statamic\Forms\Submission;

beforeEach(function (): void {
    config([
        'alt-riffraff.api_base_url' => 'https://api.riff-raff.test',
        'alt-riffraff.api_evaluate_path' => '/api/evaluate',
        'alt-riffraff.api_key' => '17|abc123',
        'alt-riffraff.excluded_content_fields' => [
            'page_uri',
            'form_reference',
            'enquiry_source',
            'honeypot',
        ],
        'alt-riffraff.duplicate_window' => 60,
        'alt-riffraff.duplicate_window_except' => [],
    ]);

    if (File::exists(base_path('content/riffraff'))) {
        File::deleteDirectory(base_path('content/riffraff'));
    }
});

afterEach(function (): void {
    Mockery::close();

    if (File::exists(base_path('content/riffraff'))) {
        File::deleteDirectory(base_path('content/riffraff'));
    }
});

/**
 * @param  array<int, array<string, mixed>>  $blueprintFields
 * @param  array<string, mixed>  $data
 */
function makeFormSubmittedEvent(
    array $blueprintFields,
    array $data,
    string $formHandle = 'contact',
    string $submissionId = 'test-submission',
    string $honeypot = 'honeypot',
): FormSubmitted {
    $blueprint = (new Blueprint)
        ->setHandle($formHandle)
        ->setNamespace('forms')
        ->setContents(['fields' => $blueprintFields]);

    $form = Mockery::mock(FormContract::class);
    $form->shouldReceive('handle')->andReturn($formHandle);
    $form->shouldReceive('blueprint')->andReturn($blueprint);
    $form->shouldReceive('honeypot')->andReturn($honeypot);

    $submission = Mockery::mock(SubmissionContract::class);
    $submission->shouldReceive('id')->andReturn($submissionId);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->shouldReceive('data')->andReturn(collect($data));

    return new FormSubmitted($submission);
}

function fakeEvaluateResponse(array $overrides = []): void
{
    Http::fake([
        'https://api.riff-raff.test/api/evaluate' => Http::response(array_merge([
            'is_spam' => false,
            'score' => 0,
            'threshold' => 100,
            'reasons' => [],
        ], $overrides), 200),
    ]);
}

/**
 * @param  array<string, mixed>  $data
 */
function submitForm(array $data = ['message' => 'Hello there'], string $formHandle = 'contact'): bool
{
    return (new FormSubmittedListener)->handle(makeFormSubmittedEvent(
        blueprintFields: [
            ['handle' => 'message', 'field' => ['type' => 'textarea']],
        ],
        data: $data,
        formHandle: $formHandle,
    ));
}

it('sends the value from a field configured as an email input', function (): void {
    fakeEvaluateResponse();

    $event = makeFormSubmittedEvent(
        blueprintFields: [
            ['handle' => 'name', 'field' => ['type' => 'text']],
            ['handle' => 'email_address', 'field' => ['type' => 'text', 'input_type' => 'email']],
            ['handle' => 'message', 'field' => ['type' => 'textarea']],
        ],
        data: [
            'name' => 'Jane Doe',
            'email_address' => 'jane@example.com',
            'message' => 'Hello there',
        ],
    );

    (new FormSubmittedListener)->handle($event);

    Http::assertSent(fn ($request): bool => $request['email'] === 'jane@example.com');
});

it('falls back to the first scalar value that validates as an email address', function (): void {
    fakeEvaluateResponse();

    $event = makeFormSubmittedEvent(
        blueprintFields: [
            ['handle' => 'name', 'field' => ['type' => 'text']],
            ['handle' => 'reply_to', 'field' => ['type' => 'text']],
            ['handle' => 'message', 'field' => ['type' => 'textarea']],
        ],
        data: [
            'name' => 'Jane Doe',
            'reply_to' => 'jane@example.com',
            'message' => 'Hello there',
        ],
    );

    (new FormSubmittedListener)->handle($event);

    Http::assertSent(fn ($request): bool => $request['email'] === 'jane@example.com');
});

it('sends no email key when no field looks like an email address', function (): void {
    fakeEvaluateResponse();

    $event = makeFormSubmittedEvent(
        blueprintFields: [
            ['handle' => 'name', 'field' => ['type' => 'text']],
            ['handle' => 'message', 'field' => ['type' => 'textarea']],
        ],
        data: [
            'name' => 'Jane Doe',
            'message' => 'Hello there',
        ],
    );

    (new FormSubmittedListener)->handle($event);

    Http::assertSent(fn ($request): bool => ! array_key_exists('email', $request->data()));
});

it('excludes configured metadata fields from the content sent to the api', function (): void {
    fakeEvaluateResponse();

    $event = makeFormSubmittedEvent(
        blueprintFields: [
            ['handle' => 'message', 'field' => ['type' => 'textarea']],
            ['handle' => 'page_uri', 'field' => ['type' => 'hidden']],
            ['handle' => 'form_reference', 'field' => ['type' => 'hidden']],
            ['handle' => 'enquiry_source', 'field' => ['type' => 'hidden']],
        ],
        data: [
            'message' => 'A genuine enquiry',
            'page_uri' => 'https://example.com/contact',
            'form_reference' => 'contact-form-1',
            'enquiry_source' => 'website',
            'honeypot' => '',
        ],
    );

    (new FormSubmittedListener)->handle($event);

    Http::assertSent(function ($request) {
        $content = $request['content'];

        return str_contains($content, 'A genuine enquiry')
            && ! str_contains($content, 'https://example.com/contact')
            && ! str_contains($content, 'contact-form-1')
            && ! str_contains($content, 'website');
    });
});

it('persists reasons alongside the spam score when a submission is held', function (): void {
    fakeEvaluateResponse([
        'is_spam' => true,
        'score' => 270,
        'threshold' => 100,
        'reasons' => [
            'Spam phrases detected: "viagra"',
            'Too many links detected: 5 links found (max allowed: 2)',
        ],
    ]);

    $event = makeFormSubmittedEvent(
        blueprintFields: [
            ['handle' => 'message', 'field' => ['type' => 'textarea']],
        ],
        data: ['message' => 'Buy viagra now'],
        submissionId: 'held-submission',
    );

    $result = (new FormSubmittedListener)->handle($event);

    expect($result)->toBeFalse();

    $stored = YAML::parse(File::get(base_path('content/riffraff/held-submission.yaml')));

    expect($stored['reasons'])->toBe([
        'Spam phrases detected: "viagra"',
        'Too many links detected: 5 links found (max allowed: 2)',
    ])->and($stored['spam_score'])->toBe(270);
});

it('stores is_spam using the api value when the score sits exactly on the threshold', function (): void {
    fakeEvaluateResponse([
        'is_spam' => true,
        'score' => 100,
        'threshold' => 100,
        'reasons' => ['Content too short: only 8 words (minimum 16 expected)'],
    ]);

    $event = makeFormSubmittedEvent(
        blueprintFields: [
            ['handle' => 'message', 'field' => ['type' => 'textarea']],
        ],
        data: ['message' => 'Too short'],
        submissionId: 'boundary-submission',
    );

    $result = (new FormSubmittedListener)->handle($event);

    expect($result)->toBeFalse();

    $stored = YAML::parse(File::get(base_path('content/riffraff/boundary-submission.yaml')));

    expect($stored['is_spam'])->toBeTrue();
});

it('lets a genuine submission through when dispatched to every registered listener', function (): void {
    fakeEvaluateResponse();

    $submission = makeFormSubmittedEvent(
        blueprintFields: [
            ['handle' => 'message', 'field' => ['type' => 'textarea']],
        ],
        data: ['message' => 'Hello there'],
    )->submission;

    expect(FormSubmitted::dispatch($submission))->not->toBeFalse();

    Http::assertSentCount(1);
});

it('drops an identical repeat to the same form for the length of the duplicate window', function (): void {
    fakeEvaluateResponse();

    expect(submitForm())->toBeTrue();

    $this->travel(59)->seconds();

    expect(submitForm())->toBeFalse();

    Http::assertSentCount(1);
});

it('lets an identical repeat through once the duplicate window has passed', function (): void {
    fakeEvaluateResponse();

    submitForm();

    $this->travel(61)->seconds();

    expect(submitForm())->toBeTrue();

    Http::assertSentCount(2);
});

it('lets a different submission to the same form through', function (): void {
    fakeEvaluateResponse();

    expect(submitForm(['message' => 'First enquiry']))->toBeTrue()
        ->and(submitForm(['message' => 'Second enquiry']))->toBeTrue();
});

it('lets the same submission to a different form through', function (): void {
    fakeEvaluateResponse();

    expect(submitForm(formHandle: 'contact'))->toBeTrue()
        ->and(submitForm(formHandle: 'newsletter'))->toBeTrue();
});

it('never drops a submission when the duplicate window is zero', function (): void {
    config(['alt-riffraff.duplicate_window' => 0]);
    fakeEvaluateResponse();

    expect(submitForm())->toBeTrue()
        ->and(submitForm())->toBeTrue();
});

it('never drops a repeat to a form listed in duplicate_window_except', function (): void {
    config(['alt-riffraff.duplicate_window_except' => ['delivery_lookup']]);
    fakeEvaluateResponse();

    expect(submitForm(formHandle: 'delivery_lookup'))->toBeTrue()
        ->and(submitForm(formHandle: 'delivery_lookup'))->toBeTrue();
});

it('drops an identical repeat even when no api credentials are configured', function (): void {
    config([
        'alt-riffraff.api_key' => '',
        'alt-riffraff.api_email' => '',
        'alt-riffraff.api_password' => '',
    ]);

    expect(submitForm())->toBeTrue()
        ->and(submitForm())->toBeFalse();
});

it('lets the submission through and logs a warning when RiffRaff cannot be reached', function (): void {
    Log::spy();
    Http::fake(['https://api.riff-raff.test/api/evaluate' => Http::failedConnection()]);

    expect(submitForm())->toBeTrue()
        ->and(File::exists(base_path('content/riffraff')))->toBeFalse();

    Log::shouldHaveReceived('warning')
        ->with('RiffRaff could not be reached, so a form submission was let through unchecked', Mockery::on(
            fn (array $context): bool => $context === ['exception' => ConnectionException::class],
        ))
        ->once();
});

it('lets the submission through when signing in cannot reach RiffRaff', function (): void {
    config([
        'alt-riffraff.api_key' => '',
        'alt-riffraff.api_email' => 'site@example.test',
        'alt-riffraff.api_password' => 'secret-password',
        'alt-riffraff.api_authentication_path' => '/api/login',
    ]);
    Http::fake(['https://api.riff-raff.test/api/login' => Http::failedConnection()]);

    expect(submitForm())->toBeTrue();
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/evaluate'));
});

it('lets the submission through and logs RiffRaff\'s message when the sign in is refused', function (int $status, string $message): void {
    Log::spy();
    config([
        'alt-riffraff.api_key' => '',
        'alt-riffraff.api_email' => 'site@example.test',
        'alt-riffraff.api_password' => 'secret-password',
        'alt-riffraff.api_authentication_path' => '/api/login',
    ]);
    Http::fake(['https://api.riff-raff.test/api/login' => Http::response(['message' => $message], $status)]);

    expect(submitForm())->toBeTrue()
        ->and(File::exists(base_path('content/riffraff')))->toBeFalse();

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/evaluate'));
    Log::shouldHaveReceived('warning')
        ->with('RiffRaff refused to sign in, so a form submission was let through unchecked', Mockery::on(
            fn (array $context): bool => $context === ['status' => $status, 'message' => $message],
        ))
        ->once();
})->with([
    'invalid credentials' => [401, 'Invalid credentials'],
    'api access disabled' => [403, 'API access is disabled for this user'],
    'two factor' => [403, 'Use device approval or an API key for accounts with two-factor authentication.'],
    'route retired' => [410, 'Signing in with an email and password has been retired.'],
]);

it('does not log the password when the sign in is refused', function (): void {
    Log::spy();
    config([
        'alt-riffraff.api_key' => '',
        'alt-riffraff.api_email' => 'site@example.test',
        'alt-riffraff.api_password' => 'secret-password',
        'alt-riffraff.api_authentication_path' => '/api/login',
    ]);
    Http::fake(['https://api.riff-raff.test/api/login' => Http::response(['message' => 'Invalid credentials'], 401)]);

    submitForm();

    Log::shouldNotHaveReceived('warning', [Mockery::any(), Mockery::on(
        fn (array $context): bool => str_contains(json_encode($context) ?: '', 'secret-password'),
    )]);
});

function submitFromAddress(?string $address): void
{
    $request = IncomingRequest::create('/contact', 'POST');

    if ($address === null) {
        $request->server->remove('REMOTE_ADDR');
    } else {
        $request->server->set('REMOTE_ADDR', $address);
    }

    app()->instance('request', $request);

    submitForm();
}

it('sends the sender IP address in the JSON body when the setting is on', function (): void {
    config(['alt-riffraff.send_ip' => true]);
    fakeEvaluateResponse();

    submitFromAddress('203.0.113.7');

    Http::assertSent(fn (Request $request): bool => $request['ip'] === '203.0.113.7'
        && $request->isJson()
        && ! str_contains($request->url(), '203.0.113.7')
        && collect($request->headers())->flatten()->every(fn (string $value): bool => ! str_contains($value, '203.0.113.7')));
});

it('sends no IP address by default', function (): void {
    fakeEvaluateResponse();

    submitFromAddress('203.0.113.7');

    Http::assertSent(fn (Request $request): bool => ! array_key_exists('ip', $request->data()));
});

it('sends no IP address when the setting is off', function (): void {
    config(['alt-riffraff.send_ip' => false]);
    fakeEvaluateResponse();

    submitFromAddress('203.0.113.7');

    Http::assertSent(fn (Request $request): bool => ! array_key_exists('ip', $request->data()));
});

it('sends no IP address when a config file published before the option has no entry for it', function (): void {
    $config = config('alt-riffraff');
    unset($config['send_ip']);
    config(['alt-riffraff' => $config]);
    fakeEvaluateResponse();

    submitFromAddress('203.0.113.7');

    Http::assertSent(fn (Request $request): bool => ! array_key_exists('ip', $request->data()));
});

it('sends no IP address when the setting is on but no address can be found', function (): void {
    config(['alt-riffraff.send_ip' => true]);
    fakeEvaluateResponse();

    submitFromAddress(null);

    Http::assertSent(fn (Request $request): bool => ! array_key_exists('ip', $request->data()));
});

it('sends no IP address when the address is not a valid one', function (): void {
    config(['alt-riffraff.send_ip' => true]);
    fakeEvaluateResponse();

    submitFromAddress('not-an-address');

    Http::assertSent(fn (Request $request): bool => ! array_key_exists('ip', $request->data()));
});

it('sends the address the application resolves behind a trusted proxy', function (): void {
    config(['alt-riffraff.send_ip' => true]);
    fakeEvaluateResponse();
    $proxied = IncomingRequest::create('/contact', 'POST', server: [
        'REMOTE_ADDR' => '10.0.0.1',
        'HTTP_X_FORWARDED_FOR' => '198.51.100.23',
    ]);
    IncomingRequest::setTrustedProxies(['10.0.0.1'], IncomingRequest::HEADER_X_FORWARDED_FOR);
    app()->instance('request', $proxied);

    try {
        submitForm();
    } finally {
        IncomingRequest::setTrustedProxies([], IncomingRequest::HEADER_X_FORWARDED_FOR);
    }

    Http::assertSent(fn (Request $request): bool => $request['ip'] === '198.51.100.23');
});

it('ignores a forwarded address from a proxy the application does not trust', function (): void {
    config(['alt-riffraff.send_ip' => true]);
    fakeEvaluateResponse();
    app()->instance('request', IncomingRequest::create('/contact', 'POST', server: [
        'REMOTE_ADDR' => '203.0.113.7',
        'HTTP_X_FORWARDED_FOR' => '198.51.100.23',
    ]));

    submitForm();

    Http::assertSent(fn (Request $request): bool => $request['ip'] === '203.0.113.7');
});

it('uses the control panel setting when the environment does not set one', function (): void {
    Addon::get('alt-design/alt-riffraff')->settings()->set(['send_ip' => true])->save();
    fakeEvaluateResponse();

    try {
        submitFromAddress('203.0.113.7');

        Http::assertSent(fn (Request $request): bool => $request['ip'] === '203.0.113.7');
    } finally {
        File::delete(resource_path('addons/alt-riffraff.yaml'));
    }
});

it('lets the environment turn the setting off over the control panel', function (): void {
    Addon::get('alt-design/alt-riffraff')->settings()->set(['send_ip' => true])->save();
    config(['alt-riffraff.send_ip' => false]);
    fakeEvaluateResponse();

    try {
        submitFromAddress('203.0.113.7');

        Http::assertSent(fn (Request $request): bool => ! array_key_exists('ip', $request->data()));
    } finally {
        File::delete(resource_path('addons/alt-riffraff.yaml'));
    }
});

it('still holds a spam submission when the IP address is sent', function (): void {
    config(['alt-riffraff.send_ip' => true]);
    fakeEvaluateResponse(['is_spam' => true, 'score' => 270, 'threshold' => 100]);

    expect(submitForm())->toBeFalse();
});

it('keeps the evaluation id with a held submission', function (): void {
    fakeEvaluateResponse(['is_spam' => true, 'score' => 270, 'evaluation_id' => 4821]);

    $event = makeFormSubmittedEvent(
        blueprintFields: [['handle' => 'message', 'field' => ['type' => 'textarea']]],
        data: ['message' => 'Buy viagra now'],
        submissionId: 'held-with-id',
    );

    (new FormSubmittedListener)->handle($event);

    $stored = YAML::parse(File::get(base_path('content/riffraff/held-with-id.yaml')));

    expect($stored['evaluation_id'])->toBe(4821)
        ->and($stored['data'])->toBe(['message' => 'Buy viagra now']);
});

it('keeps no evaluation id with a held submission when the API sends none', function (array $reply): void {
    fakeEvaluateResponse(['is_spam' => true, 'score' => 270, ...$reply]);

    $event = makeFormSubmittedEvent(
        blueprintFields: [['handle' => 'message', 'field' => ['type' => 'textarea']]],
        data: ['message' => 'Buy viagra now'],
        submissionId: 'held-without-id',
    );

    (new FormSubmittedListener)->handle($event);

    $stored = YAML::parse(File::get(base_path('content/riffraff/held-without-id.yaml')));

    expect($stored['evaluation_id'])->toBeNull();
})->with([
    'older API' => [[]],
    'null' => [['evaluation_id' => null]],
    'zero' => [['evaluation_id' => 0]],
    'text' => [['evaluation_id' => 'abc']],
]);

it('keeps the evaluation id with a submission that is let through', function (): void {
    fakeEvaluateResponse(['evaluation_id' => 4822]);

    $event = makeFormSubmittedEvent(
        blueprintFields: [['handle' => 'message', 'field' => ['type' => 'textarea']]],
        data: ['message' => 'A genuine enquiry'],
    );
    $event->submission->shouldReceive('set')->once()->with('_riffraff_evaluation_id', 4822);

    expect((new FormSubmittedListener)->handle($event))->toBeTrue();
});

it('keeps the evaluation id through a real save and reload, out of the visible data', function (): void {
    fakeEvaluateResponse(['evaluation_id' => 4823]);

    $form = RealForm::make('listener_persist')->title('Listener persist');
    $form->save();

    try {
        $submission = $form->makeSubmission();
        $submission->data(['message' => 'A genuine enquiry']);

        expect((new FormSubmittedListener)->handle(new FormSubmitted($submission)))->toBeTrue();

        $submission->save();
        $reloaded = $form->submission($submission->id());

        expect(EvaluationRecord::recall($reloaded))->toBe(4823)
            ->and($reloaded->data()->has('_riffraff_evaluation_id'))->toBeFalse()
            ->and($reloaded->data()->get('message'))->toBe('A genuine enquiry');
    } finally {
        foreach ($form->submissions() as $saved) {
            $saved->delete();
        }

        $form->delete();
    }
})->skip(! method_exists(Submission::class, 'isInternalKey'), 'This Statamic release does not keep underscore keys apart.');

it('keeps nothing with a submission that is let through when the API sends no id', function (array $reply): void {
    fakeEvaluateResponse($reply);

    $event = makeFormSubmittedEvent(
        blueprintFields: [['handle' => 'message', 'field' => ['type' => 'textarea']]],
        data: ['message' => 'A genuine enquiry'],
    );
    $event->submission->shouldNotReceive('set');

    expect((new FormSubmittedListener)->handle($event))->toBeTrue();
})->with([
    'older API' => [[]],
    'null' => [['evaluation_id' => null]],
    'zero' => [['evaluation_id' => 0]],
]);

it('gives up on RiffRaff after the timeout rather than holding the submission', function (): void {
    $timeouts = [];
    Http::fake(function (Request $request, array $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'] ?? null;

        return Http::response(['is_spam' => false, 'score' => 0, 'threshold' => 100, 'reasons' => []]);
    });

    submitForm();

    expect($timeouts)->toBe([RiffRaff::TIMEOUT_SECONDS]);
});

it('gives up on signing in after the timeout', function (): void {
    config([
        'alt-riffraff.api_key' => '',
        'alt-riffraff.api_email' => 'site@example.test',
        'alt-riffraff.api_password' => 'secret-password',
        'alt-riffraff.api_authentication_path' => '/api/login',
    ]);
    $timeouts = [];
    Http::fake(function (Request $request, array $options) use (&$timeouts) {
        $timeouts[$request->url()] = $options['timeout'] ?? null;

        return str_ends_with($request->url(), '/api/login')
            ? Http::response(['data' => '9|from-login'])
            : Http::response(['is_spam' => false, 'score' => 0, 'threshold' => 100, 'reasons' => []]);
    });

    submitForm();

    expect($timeouts)->toBe([
        'https://api.riff-raff.test/api/login' => RiffRaff::TIMEOUT_SECONDS,
        'https://api.riff-raff.test/api/evaluate' => RiffRaff::TIMEOUT_SECONDS,
    ]);
});
