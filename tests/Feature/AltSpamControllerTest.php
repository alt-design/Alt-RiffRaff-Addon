<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Statamic\Facades\Form;
use Statamic\Facades\User;
use Statamic\Facades\YAML;

beforeEach(function (): void {
    $this->user = User::make()->makeSuper()->save();

    Form::make('contact')->title('Contact')->save();

    if (File::exists(base_path('content/riffraff'))) {
        File::deleteDirectory(base_path('content/riffraff'));
    }
});

afterEach(function (): void {
    if (File::exists(base_path('content/riffraff'))) {
        File::deleteDirectory(base_path('content/riffraff'));
    }
});

/**
 * @param  array<string, mixed>  $overrides
 */
function storeHeldSubmission(string $id, array $overrides = []): void
{
    File::ensureDirectoryExists(base_path('content/riffraff'));

    File::put(
        base_path('content/riffraff/' . $id . '.yaml'),
        YAML::dump(array_merge([
            'id' => $id,
            'data' => ['message' => 'Buy cheap watches now'],
            'spam_score' => 270,
            'threshold' => 100,
            'reasons' => ['Spam phrases detected: "watches"'],
            'form_slug' => 'contact',
            'is_spam' => true,
            'flagged_at' => now()->toIso8601String(),
        ], $overrides)),
    );
}

it('shows an empty state when nothing is held', function (): void {
    $this->actingAs($this->user)
        ->get(cp_route('riffraff.index'))
        ->assertOk()
        ->assertSee('Nothing held for review');
});

it('lists held submissions with the score against the threshold', function (): void {
    storeHeldSubmission('held-one');

    $this->actingAs($this->user)
        ->get(cp_route('riffraff.index'))
        ->assertOk()
        ->assertSee('270 / 100')
        ->assertSee('170 over the threshold');
});

it('filters the list by search term', function (): void {
    storeHeldSubmission('matching', ['data' => ['message' => 'Buy cheap watches now']]);
    storeHeldSubmission('not-matching', ['data' => ['message' => 'A genuine enquiry about pricing']]);

    $response = $this->actingAs($this->user)
        ->get(cp_route('riffraff.index', ['q' => 'watches']));

    $response->assertOk()
        ->assertSee('Buy cheap watches now')
        ->assertDontSee('A genuine enquiry about pricing');
});

it('filters the list by form', function (): void {
    storeHeldSubmission('from-contact', [
        'form_slug' => 'contact-form',
        'data' => ['message' => 'A contact form enquiry'],
    ]);
    storeHeldSubmission('from-newsletter', [
        'form_slug' => 'newsletter-form',
        'data' => ['message' => 'A newsletter signup'],
    ]);

    $this->actingAs($this->user)
        ->get(cp_route('riffraff.index', ['form' => 'newsletter-form']))
        ->assertOk()
        ->assertSee('A newsletter signup')
        ->assertDontSee('A contact form enquiry');
});

it('returns a 404 rather than a server error for a missing submission', function (): void {
    $this->actingAs($this->user)
        ->get(cp_route('riffraff.show', ['id' => 'does-not-exist']))
        ->assertNotFound();
});

it('shows the reasons and readable fields for a held submission', function (): void {
    storeHeldSubmission('held-two', [
        'data' => ['name' => 'Jane Doe', 'message' => 'Buy cheap watches now'],
        'reasons' => ['Spam phrases detected: "watches"', 'Too many links detected'],
    ]);

    $this->actingAs($this->user)
        ->get(cp_route('riffraff.show', ['id' => 'held-two']))
        ->assertOk()
        ->assertSee('Spam phrases detected')
        ->assertSee('Too many links detected')
        ->assertSee('Name')
        ->assertSee('Jane Doe');
});

it('keeps a submission held when its form no longer exists', function (): void {
    storeHeldSubmission('orphaned', ['form_slug' => 'ghost-form']);

    $this->actingAs($this->user)
        ->post(cp_route('riffraff.store', ['id' => 'orphaned']))
        ->assertRedirect(cp_route('riffraff.index'));

    expect(File::exists(base_path('content/riffraff/orphaned.yaml')))->toBeTrue();
});

it('releases a submission and removes it from storage', function (): void {
    storeHeldSubmission('to-release');

    $this->actingAs($this->user)
        ->post(cp_route('riffraff.store', ['id' => 'to-release']))
        ->assertRedirect(cp_route('riffraff.index'));

    expect(File::exists(base_path('content/riffraff/to-release.yaml')))->toBeFalse();
});

describe('releasing a held submission', function (): void {
    beforeEach(function (): void {
        config([
            'alt-riffraff.api_base_url' => 'https://api.riff-raff.test',
            'alt-riffraff.api_key' => '17|abc123',
            'alt-riffraff.excluded_content_fields' => ['page_uri', 'honeypot'],
        ]);
    });

    it('reports it to RiffRaff as not spam, with the evaluation id and the content that was scored', function (): void {
        Http::fake(['https://api.riff-raff.test/api/report' => Http::response(['evaluation' => 'recorded', 'shared_learning' => 'removed'])]);
        storeHeldSubmission('to-report', [
            'data' => ['name' => 'Jane', 'message' => 'Do you deliver to Derby?', 'page_uri' => '/contact'],
            'evaluation_id' => 4821,
        ]);

        $this->actingAs($this->user)
            ->post(cp_route('riffraff.store', ['id' => 'to-report']))
            ->assertRedirect(cp_route('riffraff.index'))
            ->assertSessionHas('riffraff_success', 'Submission released. RiffRaff has recorded your report. The message was removed from shared learning.')
            ->assertSessionMissing('riffraff_warning')
            ->assertSessionMissing('success')
            ->assertSessionMissing('error');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.riff-raff.test/api/report'
            && $request->data() === [
                'type' => 'not_spam',
                'evaluation_id' => 4821,
                'content' => ' Jane Do you deliver to Derby?',
            ]);
        expect(File::exists(base_path('content/riffraff/to-report.yaml')))->toBeFalse();
    });

    it('reports one held before the id was kept with its content alone', function (): void {
        Http::fake(['https://api.riff-raff.test/api/report' => Http::response(['evaluation' => null, 'shared_learning' => 'removed'])]);
        storeHeldSubmission('older-hold');

        $this->actingAs($this->user)
            ->post(cp_route('riffraff.store', ['id' => 'older-hold']))
            ->assertSessionHas('riffraff_success', 'Submission released. The message was removed from shared learning.');

        Http::assertSent(fn (Request $request): bool => $request->data() === ['type' => 'not_spam', 'content' => ' Buy cheap watches now']);
    });

    it('says when RiffRaff had already been told', function (): void {
        Http::fake(['https://api.riff-raff.test/api/report' => Http::response(['evaluation' => 'already_reported', 'shared_learning' => 'no_content'])]);
        storeHeldSubmission('repeat', ['evaluation_id' => 7]);

        $this->actingAs($this->user)
            ->post(cp_route('riffraff.store', ['id' => 'repeat']))
            ->assertSessionHas('riffraff_success', 'Submission released. This had already been reported. No message was sent, so shared learning was not changed.');
    });

    it('still releases the submission when RiffRaff does not know the evaluation id', function (): void {
        Http::fake(['https://api.riff-raff.test/api/report' => Http::response(['message' => 'Not found'], 404)]);
        storeHeldSubmission('unknown-id', ['evaluation_id' => 999]);

        $this->actingAs($this->user)
            ->post(cp_route('riffraff.store', ['id' => 'unknown-id']))
            ->assertRedirect(cp_route('riffraff.index'))
            ->assertSessionHas('riffraff_success', 'Submission released.')
            ->assertSessionHas('riffraff_warning', fn (string $message): bool => str_starts_with($message, 'It could not be reported to RiffRaff as not spam.')
                && str_contains($message, 'RiffRaff could not find the check this submission came from'));

        expect(File::exists(base_path('content/riffraff/unknown-id.yaml')))->toBeFalse();
    });

    it('still releases the submission when RiffRaff cannot be reached', function (): void {
        Http::fake(['https://api.riff-raff.test/api/report' => Http::failedConnection()]);
        storeHeldSubmission('unreachable', ['evaluation_id' => 7]);

        $this->actingAs($this->user)
            ->post(cp_route('riffraff.store', ['id' => 'unreachable']))
            ->assertSessionHas('riffraff_success', 'Submission released.')
            ->assertSessionHas('riffraff_warning', fn (string $message): bool => str_contains($message, 'RiffRaff could not be reached'));

        expect(File::exists(base_path('content/riffraff/unreachable.yaml')))->toBeFalse();
    });

    it('still releases the submission when RiffRaff rate limits the report', function (): void {
        Http::fake(['https://api.riff-raff.test/api/report' => Http::response([], 429)]);
        storeHeldSubmission('limited', ['evaluation_id' => 7]);

        $this->actingAs($this->user)
            ->post(cp_route('riffraff.store', ['id' => 'limited']))
            ->assertSessionHas('riffraff_warning', fn (string $message): bool => str_contains($message, '30 a minute'));

        expect(File::exists(base_path('content/riffraff/limited.yaml')))->toBeFalse();
    });

    it('still releases the submission when the site is not connected, without contacting RiffRaff', function (): void {
        config(['alt-riffraff.api_key' => '']);
        Http::fake();
        storeHeldSubmission('not-connected');

        $this->actingAs($this->user)
            ->post(cp_route('riffraff.store', ['id' => 'not-connected']))
            ->assertSessionHas('riffraff_success', 'Submission released.')
            ->assertSessionHas('riffraff_warning', fn (string $message): bool => str_contains($message, 'php please riffraff:connect'));

        Http::assertNothingSent();
        expect(File::exists(base_path('content/riffraff/not-connected.yaml')))->toBeFalse();
    });

    it('does not report anything when the submission cannot be released', function (): void {
        Http::fake();
        storeHeldSubmission('orphaned', ['form_slug' => 'ghost-form', 'evaluation_id' => 7]);

        $this->actingAs($this->user)
            ->post(cp_route('riffraff.store', ['id' => 'orphaned']));

        Http::assertNothingSent();
    });

    it('shows the report outcome and a warning on the list page', function (): void {
        Http::fake(['https://api.riff-raff.test/api/report' => Http::response(['message' => 'Not found'], 404)]);
        storeHeldSubmission('shown', ['evaluation_id' => 999]);

        $this->actingAs($this->user)
            ->followingRedirects()
            ->post(cp_route('riffraff.store', ['id' => 'shown']))
            ->assertOk()
            ->assertSee('Submission released.')
            ->assertSee('It could not be reported to RiffRaff as not spam.');
    });
});

it('offers Not spam on the list and review pages', function (): void {
    storeHeldSubmission('buttons');

    $this->actingAs($this->user)->get(cp_route('riffraff.index'))->assertOk()->assertSee('Not spam');
    $this->actingAs($this->user)->get(cp_route('riffraff.show', ['id' => 'buttons']))->assertOk()->assertSee('Not spam');
});

it('deletes a single held submission', function (): void {
    storeHeldSubmission('to-delete');

    $this->actingAs($this->user)
        ->delete(cp_route('riffraff.destroy', ['id' => 'to-delete']))
        ->assertRedirect(cp_route('riffraff.index'));

    expect(File::exists(base_path('content/riffraff/to-delete.yaml')))->toBeFalse();
});

it('deletes all held submissions', function (): void {
    storeHeldSubmission('one');
    storeHeldSubmission('two');

    $this->actingAs($this->user)
        ->delete(cp_route('riffraff.destroyAll'))
        ->assertRedirect(cp_route('riffraff.index'));

    expect(File::exists(base_path('content/riffraff/one.yaml')))->toBeFalse()
        ->and(File::exists(base_path('content/riffraff/two.yaml')))->toBeFalse();
});
