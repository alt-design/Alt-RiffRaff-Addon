<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Statamic\Facades\Form;
use Statamic\Facades\User;
use Statamic\Facades\YAML;

beforeEach(function () {
    $this->user = User::make()->makeSuper()->save();

    Form::make('contact')->title('Contact')->save();

    File::deleteDirectory(base_path('content/riffraff'));
});

afterEach(function () {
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

it('stacks the table below the medium breakpoint, with no header row to force the page wider', function () {
    $this->actingAs($this->user)
        ->get(cp_route('riffraff.index'))
        ->assertOk()
        ->assertSee('rr:block rr:md:table ', false)
        ->assertSee('rr:hidden rr:md:table-header-group', false)
        ->assertSee('rr:block rr:md:table-row-group', false);
});

it('labels every value on a stacked row, and hides the labels from the medium breakpoint up', function () {
    holdOne('one');

    $html = $this->actingAs($this->user)->get(cp_route('riffraff.index'))->assertOk()->getContent();

    foreach (['Score', 'Why it was flagged', 'Submission', 'Form', 'Flagged'] as $label) {
        expect($html)->toContain('rr:md:hidden rr:block rr:text-xs rr:font-medium rr:uppercase rr:tracking-wider rr:text-gray-500 rr:mb-0.5">' . $label . '</span>');
    }
});

it('lets the buttons on a stacked row wrap', function () {
    holdOne('one');

    $this->actingAs($this->user)
        ->get(cp_route('riffraff.index'))
        ->assertSee('rr:flex rr:flex-wrap rr:items-center rr:gap-2 rr:md:justify-end', false);
});

it('lets the intro and the header wrap rather than run off the page', function () {
    $this->actingAs($this->user)
        ->get(cp_route('riffraff.index'))
        ->assertSee('rr:flex rr:flex-wrap rr:items-start rr:justify-between', false)
        ->assertSee('rr:min-w-0 rr:flex-1', false);
});

it('ships a stylesheet that has every class the pages use', function (string $view) {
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
