<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Statamic\Facades\Form;
use Statamic\Facades\User;
use Statamic\Facades\YAML;
use Statamic\Forms\Email;

// Releasing a held submission finishes what the visitor started: it joins the form's
// submissions and the form's notification emails go out, once, without being checked
// (and held) a second time.
beforeEach(function (): void {
    config([
        'alt-riffraff.api_base_url' => 'https://api.riff-raff.test',
        'alt-riffraff.api_key' => '17|abc123',
    ]);

    Mail::fake();
    Http::fake([
        'https://api.riff-raff.test/api/report' => Http::response(['evaluation' => 'recorded', 'shared_learning' => 'removed']),
        'https://api.riff-raff.test/api/evaluate' => Http::response(['is_spam' => true, 'score' => 270, 'threshold' => 100]),
    ]);

    $this->user = User::make()->makeSuper()->save();

    File::deleteDirectory(base_path('content/riffraff'));
});

afterEach(function (): void {
    File::deleteDirectory(base_path('content/riffraff'));

    Form::find('enquiry')?->submissions()->each->delete();
    Form::find('enquiry')?->delete();
});

/**
 * @param  array<string, mixed>  $data
 */
function holdEnquiry(string $id, array $data = ['name' => 'Jane', 'message' => 'Do you deliver to Derby?']): void
{
    File::ensureDirectoryExists(base_path('content/riffraff'));

    File::put(base_path('content/riffraff/' . $id . '.yaml'), YAML::dump([
        'id' => $id,
        'data' => $data,
        'spam_score' => 270,
        'threshold' => 100,
        'reasons' => [],
        'form_slug' => 'enquiry',
        'is_spam' => true,
        'flagged_at' => now()->toIso8601String(),
    ]));
}

function enquiryForm(bool $store = true): void
{
    Form::make('enquiry')
        ->title('Enquiry')
        ->store($store)
        ->email([['to' => 'office@example.com', 'subject' => 'New enquiry']])
        ->save();
}

it('sends the form notification email when a held submission is released', function (): void {
    enquiryForm();
    holdEnquiry('to-release');

    $this->actingAs($this->user)
        ->post(cp_route('riffraff.store', ['id' => 'to-release']))
        ->assertRedirect(cp_route('riffraff.index'))
        ->assertSessionHas('riffraff_success');

    Mail::assertSent(Email::class, 1);
});

it('adds the released submission to the form as a finished one, with what was submitted', function (): void {
    enquiryForm();
    // Statamic 6 marks a submission as in progress until it is finalised, and that marker
    // is part of the data held.
    holdEnquiry('with-marker', ['name' => 'Jane', 'message' => 'Do you deliver to Derby?', '_partial' => true]);

    $this->actingAs($this->user)->post(cp_route('riffraff.store', ['id' => 'with-marker']));

    $submissions = Form::find('enquiry')->submissions();

    expect($submissions)->toHaveCount(1)
        ->and($submissions->first()->get('message'))->toBe('Do you deliver to Derby?')
        ->and($submissions->first()->get('_partial'))->toBeNull();
});

it('does not check or hold the submission again as it is released', function (): void {
    enquiryForm();
    holdEnquiry('once-only');

    $this->actingAs($this->user)->post(cp_route('riffraff.store', ['id' => 'once-only']));

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/api/evaluate'));
    expect(File::files(base_path('content/riffraff')))->toBeEmpty();
});

it('sends the email without keeping the submission on a form that does not store them', function (): void {
    enquiryForm(store: false);
    holdEnquiry('not-stored');

    $this->actingAs($this->user)->post(cp_route('riffraff.store', ['id' => 'not-stored']));

    Mail::assertSent(Email::class, 1);
    expect(Form::find('enquiry')->submissions())->toBeEmpty()
        ->and(File::exists(base_path('content/riffraff/not-stored.yaml')))->toBeFalse();
});
