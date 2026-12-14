<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Statamic\Facades\Form;
use Statamic\Facades\User;
use Statamic\Facades\YAML;

beforeEach(function (): void {
    $this->user = User::make()->makeSuper()->save();

    Form::make('contact')->title('Contact')->save();

    File::deleteDirectory(base_path('content/riffraff'));
});

afterEach(function (): void {
    File::deleteDirectory(base_path('content/riffraff'));
});

function holdOne(string $id): void
{
    File::ensureDirectoryExists(base_path('content/riffraff'));

    File::put(base_path('content/riffraff/' . $id . '.yaml'), YAML::dump([
        'id' => $id,
        'data' => ['message' => 'Buy cheap watches now'],
        'spam_score' => 270,
        'threshold' => 100,
        'reasons' => ['Spam phrases detected: "watches"'],
        'form_slug' => 'contact',
        'is_spam' => true,
        'flagged_at' => now()->toIso8601String(),
    ]));
}

it('stacks the table below the medium breakpoint, with no header row to force the page wider', function (): void {
    $this->actingAs($this->user)
        ->get(cp_route('riffraff.index'))
        ->assertOk()
        ->assertSee('rr:block rr:md:table ', false)
        ->assertSee('rr:hidden rr:md:table-header-group', false)
        ->assertSee('rr:block rr:md:table-row-group', false);
});

it('labels every value on a stacked row, and hides the labels from the medium breakpoint up', function (): void {
    holdOne('one');

    $html = $this->actingAs($this->user)->get(cp_route('riffraff.index'))->assertOk()->getContent();

    foreach (['Score', 'Why it was flagged', 'Submission', 'Form', 'Flagged'] as $label) {
        expect($html)->toContain('rr:md:hidden rr:block rr:text-xs rr:font-medium rr:uppercase rr:tracking-wider rr:text-gray-500 rr:mb-0.5">' . $label . '</span>');
    }
});

it('lets the buttons on a stacked row wrap', function (): void {
    holdOne('one');

    $this->actingAs($this->user)
        ->get(cp_route('riffraff.index'))
        ->assertSee('rr:flex rr:flex-wrap rr:items-center rr:gap-2 rr:md:justify-end', false);
});

it('lets the intro and the header wrap rather than run off the page', function (): void {
    $this->actingAs($this->user)
        ->get(cp_route('riffraff.index'))
        ->assertSee('rr:flex rr:flex-wrap rr:items-start rr:justify-between', false)
        ->assertSee('rr:min-w-0 rr:flex-1', false);
});

it('keeps the form filter inside a 320px screen', function (): void {
    holdOne('one');

    $html = $this->actingAs($this->user)->get(cp_route('riffraff.index'))->assertOk()->getContent();

    expect($html)->toContain('<div class="rr:w-full rr:sm:w-auto">' . "\n" . '                    <label for="riffraff-form"')
        ->and($html)->toContain('class="rr:max-w-full rr:rounded-md');
});

it('uses table roles on the stacked layout, which display changes would otherwise strip', function (): void {
    holdOne('one');

    $html = $this->actingAs($this->user)->get(cp_route('riffraff.index'))->assertOk()->getContent();

    expect(substr_count($html, 'role="columnheader" scope="col"'))->toBe(6)
        ->and($html)->toContain('<table role="table"')
        ->and($html)->toContain('<tbody role="rowgroup"')
        ->and(substr_count($html, 'role="cell"'))->toBe(6)
        ->and(substr_count($html, '<tr role="row"'))->toBe(2);
});

it('gives each row buttons names that start with the visible text and say which submission', function (): void {
    holdOne('one');

    $this->actingAs($this->user)
        ->get(cp_route('riffraff.index'))
        ->assertSee('aria-label="Review, contact form, flagged ', false)
        ->assertSee('aria-label="Not spam, contact form, flagged ', false);
});

it('uses a green that is dark enough for white text on the Not spam buttons', function (string $view): void {
    holdOne('one');

    $url = $view === 'index' ? cp_route('riffraff.index') : cp_route('riffraff.show', ['id' => 'one']);

    $this->actingAs($this->user)->get($url)->assertOk()
        ->assertSee('rr:bg-green-700 rr:hover:bg-green-800', false)
        ->assertDontSee('rr:bg-green-600', false);
})->with(['index', 'show']);

it('announces the outcome of a release without taking focus itself', function (): void {
    $this->actingAs($this->user)
        ->withSession(['riffraff_success' => 'Released.', 'riffraff_warning' => 'It could not be reported.', 'riffraff_error' => 'Failed.'])
        ->get(cp_route('riffraff.index'))
        ->assertSee('role="status" class="rr:bg-green-50', false)
        ->assertSee('role="status" class="rr:bg-amber-50', false)
        ->assertSee('role="alert" class="rr:bg-red-50', false)
        ->assertDontSee('tabindex="-1"', false)
        ->assertDontSee('riffraff-outcome', false);
});

it('puts every message above the heading, so it is the first thing read when the CP focuses the card', function (): void {
    $html = $this->actingAs($this->user)
        ->withSession(['riffraff_success' => 'Released.', 'riffraff_warning' => 'Not reported.', 'riffraff_error' => 'Failed.'])
        ->get(cp_route('riffraff.index'))
        ->assertOk()
        ->getContent();

    $heading = strpos($html, 'Held spam submissions</h1>');

    foreach (['Released.', 'Not reported.', 'Failed.'] as $message) {
        expect(strpos($html, $message))->not->toBeFalse()->toBeLessThan($heading);
    }
});

it('anchors the delete all panel to the right of its trigger at every width', function (): void {
    holdOne('one');

    $this->actingAs($this->user)
        ->get(cp_route('riffraff.index'))
        ->assertSee('rr:absolute rr:right-0 rr:z-10', false)
        ->assertDontSee('rr:md:left-auto', false);
});

it('spells the product RiffRaff in the text of both pages', function (): void {
    foreach (['index', 'show'] as $view) {
        expect((string) File::get(__DIR__ . '/../../resources/views/' . $view . '.blade.php'))->not->toContain('Riff-Raff');
    }
});

it('starts amber and red messages with a word that does not rely on colour', function (): void {
    $this->actingAs($this->user)
        ->withSession(['riffraff_warning' => 'It could not be reported.', 'riffraff_error' => 'Failed.'])
        ->get(cp_route('riffraff.index'))
        ->assertSee('Warning:</strong> It could not be reported.', false)
        ->assertSee('Problem:</strong> Failed.', false);
});

it('closes the delete all panel on Escape and returns focus to its summary', function (): void {
    holdOne('one');

    $this->actingAs($this->user)
        ->get(cp_route('riffraff.index'))
        ->assertSee("event.key === 'Escape'", false)
        ->assertSee("this.querySelector('summary').focus()", false);
});

it('uses a quota warning colour dark enough to read', function (): void {
    $html = (string) File::get(__DIR__ . '/../../resources/views/index.blade.php');

    expect($html)->not->toContain('rr:text-orange-600')->and($html)->toContain('rr:text-orange-700');
});

it('ships a stylesheet that has every class the pages use', function (string $view): void {
    $manifest = json_decode((string) File::get(__DIR__ . '/../../resources/dist/build/manifest.json'), true);
    $stylesheet = (string) File::get(__DIR__ . '/../../resources/dist/build/' . $manifest['resources/css/riffraff.css']['file']);

    preg_match_all('/rr:[A-Za-z0-9:\-\[\]\(\)\.\/%]+/', (string) File::get(__DIR__ . '/../../resources/views/' . $view), $matches);

    $missing = collect($matches[0])
        ->unique()
        ->reject(fn (string $class): bool => str_contains($stylesheet, '.' . preg_replace('/([:.\/\[\]\(\)%])/', '\\\\$1', $class)))
        ->values()
        ->all();

    expect($missing)->toBe([]);
})->with(['index.blade.php', 'show.blade.php']);
