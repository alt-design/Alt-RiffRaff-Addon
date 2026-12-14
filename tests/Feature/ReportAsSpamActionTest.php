<?php

declare(strict_types=1);

use AltDesign\RiffRaff\Actions\ReportAsSpam;
use AltDesign\RiffRaff\Support\EvaluationRecord;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Statamic\Contracts\Forms\Submission as SubmissionContract;
use Statamic\Facades\Form;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Statamic\Forms\Submission;

const ACTION_REPORT_URL = 'https://api.riff-raff.test/api/report';

beforeEach(function (): void {
    config([
        'alt-riffraff.api_base_url' => 'https://api.riff-raff.test',
        'alt-riffraff.api_key' => '17|abc123',
        'alt-riffraff.excluded_content_fields' => ['page_uri', 'honeypot'],
    ]);

    $this->form = Form::make('contact')->title('Contact');
    $this->form->save();
});

afterEach(function (): void {
    foreach ($this->form->submissions() as $submission) {
        $submission->delete();
    }

    $this->form->delete();

    foreach (['riffraff-viewer', 'submissions-only'] as $handle) {
        Role::find($handle)?->delete();
    }
});

/**
 * @param  array<string, mixed>  $data
 */
function savedSubmission(array $data = ['name' => 'Jane', 'message' => 'Buy cheap watches now', 'page_uri' => '/contact'], ?int $evaluationId = null): Submission
{
    $submission = test()->form->makeSubmission();
    $submission->data($data);

    if ($evaluationId !== null) {
        EvaluationRecord::remember($submission, $evaluationId);
    }

    $submission->save();

    return test()->form->submission($submission->id());
}

function runAction(Submission ...$submissions): array
{
    $action = (new ReportAsSpam)->context(['view' => 'list']);

    return $action->run(collect($submissions), []);
}

it('is offered on form submissions and nothing else', function (): void {
    $action = new ReportAsSpam;

    expect($action->visibleTo(savedSubmission()))->toBeTrue()
        ->and($action->visibleTo($this->form))->toBeFalse()
        ->and($action->visibleTo(User::make()))->toBeFalse();
});

it('is limited to people who can view RiffRaff', function (): void {
    $submission = savedSubmission();
    $editor = User::make()->id('editor');
    $viewer = User::make()->id('viewer')->assignRole(
        tap(Role::make('riffraff-viewer')->permissions(['view riffraff', 'view contact form submissions']))->save()
    );
    $super = User::make()->id('super')->makeSuper();

    expect((new ReportAsSpam)->authorize($editor, $submission))->toBeFalse()
        ->and((new ReportAsSpam)->authorize($viewer, $submission))->toBeTrue()
        ->and((new ReportAsSpam)->authorize($super, $submission))->toBeTrue();
});

it('reports a submission as spam with its evaluation id and the content that was scored', function (): void {
    Http::fake([ACTION_REPORT_URL => Http::response(['evaluation' => 'recorded', 'shared_learning' => 'stored'])]);
    $submission = savedSubmission(evaluationId: 77);

    $result = runAction($submission);

    Http::assertSent(fn (Request $request): bool => $request->data() === [
        'type' => 'spam',
        'evaluation_id' => 77,
        'content' => ' Jane Buy cheap watches now',
    ]);
    expect($result['message'])->toBe('RiffRaff has recorded your report. The message was added to shared learning.');
});

it('reports a submission from before the id was kept with its content alone', function (): void {
    Http::fake([ACTION_REPORT_URL => Http::response(['evaluation' => null, 'shared_learning' => 'stored'])]);

    $result = runAction(savedSubmission());

    Http::assertSent(fn (Request $request): bool => ! array_key_exists('evaluation_id', $request->data())
        && $request['content'] === ' Jane Buy cheap watches now');
    expect($result['message'])->toBe('The message was added to shared learning.');
});

it('says when RiffRaff had already been told', function (): void {
    Http::fake([ACTION_REPORT_URL => Http::response(['evaluation' => 'already_reported', 'shared_learning' => 'duplicate'])]);

    $result = runAction(savedSubmission(evaluationId: 5));

    expect($result['message'])->toBe('This had already been reported. The message was already in shared learning.');
});

it('fails with the reason when the evaluation id is unknown', function (): void {
    Http::fake([ACTION_REPORT_URL => Http::response(['message' => 'Not found'], 404)]);

    expect(fn (): array => runAction(savedSubmission(evaluationId: 999)))
        ->toThrow(Exception::class, 'RiffRaff could not find the check this submission came from');
});

it('fails with the reason when RiffRaff cannot be reached', function (): void {
    Http::fake([ACTION_REPORT_URL => Http::failedConnection()]);

    expect(fn (): array => runAction(savedSubmission(evaluationId: 5)))
        ->toThrow(Exception::class, 'RiffRaff could not be reached');
});

it('reports each of several submissions and counts them', function (): void {
    Http::fake([ACTION_REPORT_URL => Http::response(['evaluation' => 'recorded', 'shared_learning' => 'stored'])]);

    $result = runAction(savedSubmission(evaluationId: 1), savedSubmission(evaluationId: 2));

    Http::assertSentCount(2);
    expect($result['message'])->toBe('2 submissions reported. RiffRaff has recorded your report. The message was added to shared learning.');
});

it('says how many were reported when some fail', function (): void {
    Http::fake([ACTION_REPORT_URL => Http::sequence()
        ->push(['evaluation' => 'recorded', 'shared_learning' => 'stored'])
        ->push(['message' => 'Too Many Attempts.'], 429),
    ]);

    expect(fn (): array => runAction(savedSubmission(evaluationId: 1), savedSubmission(evaluationId: 2)))
        ->toThrow(Exception::class, '1 of 2 submissions were reported. RiffRaff limits reports to 30 a minute.');
});

it('signs in once for the whole run', function (): void {
    config(['alt-riffraff.api_key' => '', 'alt-riffraff.api_email' => 'site@example.test', 'alt-riffraff.api_password' => 'secret-password']);
    Http::fake([
        'https://api.riff-raff.test/api/login' => Http::response(['data' => '9|from-login']),
        ACTION_REPORT_URL => Http::response(['evaluation' => 'recorded', 'shared_learning' => 'stored']),
    ]);

    runAction(savedSubmission(evaluationId: 1), savedSubmission(evaluationId: 2), savedSubmission(evaluationId: 3));

    Http::assertSentCount(4);
});

it('stops at the first connection failure and says how many were not attempted', function (): void {
    Http::fake([ACTION_REPORT_URL => Http::sequence()
        ->push(['evaluation' => 'recorded', 'shared_learning' => 'stored'])
        ->pushFailedConnection(),
    ]);

    expect(fn (): array => runAction(
        savedSubmission(evaluationId: 1),
        savedSubmission(evaluationId: 2),
        savedSubmission(evaluationId: 3),
        savedSubmission(evaluationId: 4),
    ))->toThrow(Exception::class, '1 of 4 submissions were reported. 2 were not attempted. RiffRaff could not be reached');

    Http::assertSentCount(2);
});

it('stops when RiffRaff rate limits the run', function (): void {
    Http::fake([ACTION_REPORT_URL => Http::sequence()
        ->push(['evaluation' => 'recorded', 'shared_learning' => 'stored'])
        ->push([], 429),
    ]);

    expect(fn (): array => runAction(savedSubmission(evaluationId: 1), savedSubmission(evaluationId: 2), savedSubmission(evaluationId: 3)))
        ->toThrow(Exception::class, '1 of 3 submissions were reported. 1 was not attempted. RiffRaff limits reports to 30 a minute.');

    Http::assertSentCount(2);
});

it('carries on past a submission RiffRaff does not recognise', function (): void {
    Http::fake([ACTION_REPORT_URL => Http::sequence()
        ->push(['message' => 'Not found'], 404)
        ->push(['evaluation' => 'recorded', 'shared_learning' => 'stored']),
    ]);

    expect(fn (): array => runAction(savedSubmission(evaluationId: 1), savedSubmission(evaluationId: 2)))
        ->toThrow(Exception::class, '1 of 2 submissions were reported. RiffRaff could not find the check');

    Http::assertSentCount(2);
});

it('runs from the control panel submissions list', function (): void {
    Http::fake([ACTION_REPORT_URL => Http::response(['evaluation' => 'recorded', 'shared_learning' => 'stored'])]);
    $submission = savedSubmission(evaluationId: 31);

    $this->actingAs(User::make()->makeSuper()->save())
        ->postJson(cp_route('forms.submissions.actions.run', 'contact'), [
            'action' => 'report_as_spam',
            'selections' => [$submission->id()],
            'context' => [],
            'values' => [],
        ])
        ->assertOk()
        ->assertJson(['success' => true, 'message' => 'RiffRaff has recorded your report. The message was added to shared learning.']);

    Http::assertSent(fn (Request $request): bool => $request['evaluation_id'] === 31);
});

it('is listed as an action for a form submission', function (): void {
    $submission = savedSubmission();

    $this->actingAs(User::make()->makeSuper()->save())
        ->postJson(cp_route('forms.submissions.actions.bulk', 'contact'), [
            'selections' => [$submission->id()],
            'context' => [],
        ])
        ->assertOk()
        ->assertJsonFragment(['handle' => 'report_as_spam', 'title' => 'Report to RiffRaff as spam']);
});

it('refuses a user who cannot view RiffRaff', function (): void {
    Http::fake();
    $submission = savedSubmission(evaluationId: 31);
    $role = tap(Role::make('submissions-only')->permissions(['access cp', 'view contact form submissions']))->save();
    $user = User::make()->assignRole($role)->save();

    $this->actingAs($user)
        ->postJson(cp_route('forms.submissions.actions.run', 'contact'), [
            'action' => 'report_as_spam',
            'selections' => [$submission->id()],
            'context' => [],
            'values' => [],
        ])
        ->assertForbidden();

    Http::assertNothingSent();
});

it('keeps the evaluation id out of the submission data and its emails', function (): void {
    $submission = savedSubmission(evaluationId: 77);

    expect($submission->data()->all())->not->toHaveKey('_riffraff_evaluation_id')
        ->and($submission->toArray())->not->toHaveKey('_riffraff_evaluation_id')
        ->and(EvaluationRecord::recall($submission))->toBe(77);
});

it('does not keep the id where this Statamic would store it as a field', function (): void {
    $stored = collect();
    $submission = Mockery::mock(SubmissionContract::class);
    $submission->shouldReceive('set')->andReturnUsing(function (string $key, mixed $value) use ($stored): void {
        $stored->put($key, $value);
    });
    $submission->shouldReceive('data')->andReturnUsing(function (?array $replacement = null) use ($stored) {
        if ($replacement !== null) {
            $stored->forget($stored->keys()->all());
            $stored->merge($replacement)->each(fn (mixed $value, string $key) => $stored->put($key, $value));
        }

        return $stored;
    });

    EvaluationRecord::remember($submission, 77);

    expect($stored->all())->toBe([]);
});

it('treats a stored value that is not a valid id as absent', function (mixed $value): void {
    $submission = Mockery::mock(SubmissionContract::class);
    $submission->shouldReceive('get')->with('_riffraff_evaluation_id')->andReturn($value);

    expect(EvaluationRecord::recall($submission))->toBeNull();
})->with([
    'missing' => [null],
    'zero' => [0],
    'negative' => [-4],
    'text' => ['77'],
]);
