<?php

declare(strict_types=1);

use AltDesign\RiffRaff\Actions\ReportAsSpam;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Statamic\Facades\Form;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Statamic\Facades\YAML;

beforeEach(function (): void {
    config([
        'alt-riffraff.api_base_url' => 'https://api.riff-raff.test',
        'alt-riffraff.api_key' => '17|abc123',
    ]);

    $this->contact = Form::make('contact')->title('Contact');
    $this->contact->save();
    Form::make('quotes')->title('Quotes')->save();

    File::deleteDirectory(base_path('content/riffraff'));
});

afterEach(function (): void {
    File::deleteDirectory(base_path('content/riffraff'));

    foreach ($this->contact->submissions() as $submission) {
        $submission->delete();
    }

    foreach (['riffraff-only', 'riffraff-contact'] as $handle) {
        Role::find($handle)?->delete();
    }
});

function userWith(array $permissions): mixed
{
    $handle = in_array('view contact form submissions', $permissions, true) ? 'riffraff-contact' : 'riffraff-only';
    Role::make($handle)->permissions($permissions)->save();

    return User::make()->assignRole($handle)->save();
}

function holdFor(string $id, string $form): void
{
    File::ensureDirectoryExists(base_path('content/riffraff'));

    File::put(base_path('content/riffraff/' . $id . '.yaml'), YAML::dump([
        'id' => $id,
        'data' => ['message' => 'Secret of the ' . $form . ' form'],
        'spam_score' => 270,
        'threshold' => 100,
        'reasons' => ['Spam phrases detected'],
        'form_slug' => $form,
        'is_spam' => true,
        'evaluation_id' => 5,
        'flagged_at' => now()->toIso8601String(),
    ]));
}

it('refuses the report action on a form the user cannot view submissions for', function (): void {
    Http::fake();
    $submission = $this->contact->makeSubmission();
    $submission->data(['message' => 'Hello']);
    $submission->save();
    $user = userWith(['access cp', 'view riffraff']);

    expect((new ReportAsSpam)->authorize($user, $this->contact->submission($submission->id())))->toBeFalse();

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

it('allows the report action with both view riffraff and access to the form', function (): void {
    $submission = $this->contact->makeSubmission();
    $submission->data(['message' => 'Hello']);
    $submission->save();
    $user = userWith(['access cp', 'view riffraff', 'view contact form submissions']);

    expect((new ReportAsSpam)->authorize($user, $this->contact->submission($submission->id())))->toBeTrue();
});

it('refuses to show, release or delete a held submission from a form the user cannot view', function (string $method, string $route): void {
    Http::fake();
    holdFor('held-1', 'contact');
    $user = userWith(['access cp', 'view riffraff']);

    $this->actingAs($user)->call($method, cp_route($route, ['id' => 'held-1']))->assertForbidden();

    expect(File::exists(base_path('content/riffraff/held-1.yaml')))->toBeTrue()
        ->and($this->contact->submissions()->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'show' => ['GET', 'riffraff.show'],
    'release' => ['POST', 'riffraff.store'],
    'delete' => ['DELETE', 'riffraff.destroy'],
]);

it('lists and deletes only the held submissions from forms the user can view', function (): void {
    holdFor('contact-hold', 'contact');
    holdFor('quotes-hold', 'quotes');
    $user = userWith(['access cp', 'view riffraff', 'view contact form submissions', 'delete contact form submissions']);

    $this->actingAs($user)
        ->get(cp_route('riffraff.index'))
        ->assertOk()
        ->assertSee('Secret of the contact form')
        ->assertDontSee('Secret of the quotes form');

    $this->actingAs($user)->delete(cp_route('riffraff.destroyAll'))->assertRedirect();

    expect(File::exists(base_path('content/riffraff/contact-hold.yaml')))->toBeFalse()
        ->and(File::exists(base_path('content/riffraff/quotes-hold.yaml')))->toBeTrue();
});

it('lets a user with access to the form show, release and delete its held submissions', function (): void {
    Http::fake();
    holdFor('held-1', 'contact');
    holdFor('held-2', 'contact');
    $user = userWith(['access cp', 'view riffraff', 'view contact form submissions', 'delete contact form submissions', 'manage contact form spam']);

    $this->actingAs($user)->get(cp_route('riffraff.show', ['id' => 'held-1']))->assertOk();
    $this->actingAs($user)->post(cp_route('riffraff.store', ['id' => 'held-1']))->assertRedirect();
    $this->actingAs($user)->delete(cp_route('riffraff.destroy', ['id' => 'held-2']))->assertRedirect();

    expect(File::exists(base_path('content/riffraff/held-1.yaml')))->toBeFalse()
        ->and(File::exists(base_path('content/riffraff/held-2.yaml')))->toBeFalse();
});

it('refuses a view-only user the delete and release abilities', function (string $method, string $route): void {
    Http::fake();
    holdFor('held-1', 'contact');
    $user = userWith(['access cp', 'view riffraff', 'view contact form submissions']);

    $this->actingAs($user)->call($method, cp_route($route, ['id' => 'held-1']))->assertForbidden();

    expect(File::exists(base_path('content/riffraff/held-1.yaml')))->toBeTrue()
        ->and($this->contact->submissions()->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'release' => ['POST', 'riffraff.store'],
    'delete' => ['DELETE', 'riffraff.destroy'],
]);

it('leaves held submissions alone when a view-only user deletes all', function (): void {
    holdFor('held-1', 'contact');
    $user = userWith(['access cp', 'view riffraff', 'view contact form submissions']);

    $this->actingAs($user)->delete(cp_route('riffraff.destroyAll'))->assertRedirect();

    expect(File::exists(base_path('content/riffraff/held-1.yaml')))->toBeTrue();
});

it('does not let managing spam stand in for deleting submissions', function (): void {
    holdFor('held-1', 'contact');
    $user = userWith(['access cp', 'view riffraff', 'view contact form submissions', 'manage contact form spam']);

    $this->actingAs($user)->delete(cp_route('riffraff.destroy', ['id' => 'held-1']))->assertForbidden();
});

it('lets a super user deal with any held submission', function (): void {
    Http::fake();
    holdFor('held-1', 'quotes');

    $this->actingAs(User::make()->makeSuper()->save())
        ->get(cp_route('riffraff.show', ['id' => 'held-1']))
        ->assertOk();
});
