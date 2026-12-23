<?php

declare(strict_types=1);

use AltDesign\RiffRaff\Listeners\FormSubmittedListener;
use AltDesign\RiffRaff\Support\HeldUploads;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Statamic\Events\FormSubmitted;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Form;
use Statamic\Facades\User;
use Statamic\Facades\YAML;

// Statamic deletes a submission's uploads the moment it is turned away, so these go through
// its own form route: only that shows a file surviving being held.
beforeEach(function (): void {
    config([
        'alt-riffraff.api_base_url' => 'https://api.riff-raff.test',
        'alt-riffraff.api_key' => '17|abc123',
        'mail.default' => 'array',
    ]);

    Http::fake([
        'https://api.riff-raff.test/api/report' => Http::response(['evaluation' => 'recorded', 'shared_learning' => 'removed']),
        'https://api.riff-raff.test/api/evaluate' => Http::response(['is_spam' => true, 'score' => 270, 'threshold' => 100]),
    ]);

    Storage::fake('local');
    Storage::fake('cvs');

    AssetContainer::make('cvs')->disk('cvs')->save();

    $this->user = User::make()->makeSuper()->save();

    File::deleteDirectory(base_path('content/riffraff'));
});

afterEach(function (): void {
    File::deleteDirectory(base_path('content/riffraff'));

    Form::find('vacancy')?->submissions()->each->delete();
    Form::find('vacancy')?->delete();
    Blueprint::find('forms.vacancy')?->delete();
    AssetContainer::find('cvs')?->delete();
});

/**
 * @param  array<string, mixed>  $cvField
 */
function vacancyForm(array $cvField = ['type' => 'assets', 'container' => 'cvs', 'max_files' => 1]): void
{
    Blueprint::make('vacancy')->setNamespace('forms')->setContents(['fields' => [
        ['handle' => 'name', 'field' => ['type' => 'text']],
        ['handle' => 'cv', 'field' => $cvField],
    ]])->save();

    Form::make('vacancy')
        ->title('Vacancy')
        ->email([['to' => 'jobs@example.com', 'subject' => 'New application', 'attachments' => true]])
        ->save();
}

/**
 * @return array<string, mixed>
 */
function holdApplication(mixed $test, mixed $cv): array
{
    $test->withHeader('Content-Type', 'multipart/form-data')
        ->post(route('statamic.forms.submit', 'vacancy'), ['name' => 'Jane', 'cv' => $cv])
        ->assertRedirect()
        ->assertSessionHas('form.vacancy.success');

    $held = File::files(base_path('content/riffraff'));

    expect($held)->toHaveCount(1)
        ->and(Form::find('vacancy')->submissions())->toBeEmpty();

    return YAML::parse($held[0]->getContents());
}

function cv(string $name = 'cv.pdf', string $contents = 'ten years of joinery'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $contents);
}

/**
 * @return array<int, string>
 */
function heldFiles(): array
{
    return Storage::disk('local')->allFiles('riffraff/held');
}

it('puts a file back in its asset container when the submission is released', function (): void {
    vacancyForm();
    $held = holdApplication($this, cv());

    expect(Storage::disk('cvs')->allFiles())->not->toContain('cv.pdf')
        ->and(heldFiles())->toHaveCount(1);

    $this->actingAs($this->user)
        ->post(cp_route('riffraff.store', ['id' => $held['id']]))
        ->assertSessionHas('riffraff_success');

    $submissions = Form::find('vacancy')->submissions();

    expect($submissions)->toHaveCount(1)
        ->and($submissions->first()->get('name'))->toBe('Jane')
        ->and($submissions->first()->get('cv'))->toBe('cv.pdf')
        ->and(Storage::disk('cvs')->get('cv.pdf'))->toBe('ten years of joinery')
        ->and(heldFiles())->toBeEmpty();
});

it('puts back every file sent to a field that takes several', function (): void {
    vacancyForm(['type' => 'assets', 'container' => 'cvs']);
    $held = holdApplication($this, [cv('cv.pdf', 'the cv'), cv('letter.pdf', 'the letter')]);

    $this->actingAs($this->user)->post(cp_route('riffraff.store', ['id' => $held['id']]));

    expect(Form::find('vacancy')->submissions()->first()->get('cv'))->toBe(['cv.pdf', 'letter.pdf'])
        ->and(Storage::disk('cvs')->get('cv.pdf'))->toBe('the cv')
        ->and(Storage::disk('cvs')->get('letter.pdf'))->toBe('the letter');
});

it('attaches a file the form only emails, then clears it away', function (): void {
    vacancyForm(['type' => 'files', 'max_files' => 1]);
    $held = holdApplication($this, cv());

    // Statamic 5 leaves its own temporary copy behind when a submission is turned away.
    $leftByStatamic = array_values(array_diff(Storage::disk('local')->allFiles(), heldFiles()));

    $this->actingAs($this->user)->post(cp_route('riffraff.store', ['id' => $held['id']]));

    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    $attachments = $messages->first()?->getOriginalMessage()->getAttachments() ?? [];

    expect($messages)->toHaveCount(1)
        ->and($attachments)->toHaveCount(1)
        ->and($attachments[0]->getBody())->toBe('ten years of joinery')
        ->and($attachments[0]->getFilename())->toBe('cv.pdf')
        ->and(Storage::disk('local')->allFiles())->toBe($leftByStatamic);
});

it('deletes the files with the held submission', function (string $route): void {
    vacancyForm();
    $held = holdApplication($this, cv());

    expect(heldFiles())->toHaveCount(1);

    $this->actingAs($this->user)->delete(cp_route($route, $route === 'riffraff.destroy' ? ['id' => $held['id']] : []));

    expect(heldFiles())->toBeEmpty();
})->with(['on its own' => 'riffraff.destroy', 'with all the others' => 'riffraff.destroyAll']);

it('releases a submission whose file is gone without naming a file', function (): void {
    vacancyForm();
    $held = holdApplication($this, cv());
    Storage::disk('local')->deleteDirectory('riffraff/held');

    $this->actingAs($this->user)
        ->post(cp_route('riffraff.store', ['id' => $held['id']]))
        ->assertSessionHas('riffraff_success');

    $released = Form::find('vacancy')->submissions()->first();

    expect($released->get('name'))->toBe('Jane')
        ->and($released->get('cv'))->toBeNull();
});

it('keeps a held submission whose file has no field to go back to', function (): void {
    vacancyForm();
    $held = holdApplication($this, cv());
    $held['uploads'] = ['old_cv' => $held['uploads']['cv']];
    File::put(File::files(base_path('content/riffraff'))[0]->getPathname(), YAML::dump($held));

    $this->actingAs($this->user)
        ->post(cp_route('riffraff.store', ['id' => $held['id']]))
        ->assertSessionHas('riffraff_error', 'This submission has a file for a field the form no longer has, so it could not be released. Field: old_cv.');

    expect(heldFiles())->toHaveCount(1)
        ->and(File::files(base_path('content/riffraff')))->toHaveCount(1)
        ->and(Form::find('vacancy')->submissions())->toBeEmpty();
});

it('keeps a held submission whose file cannot be read', function (): void {
    vacancyForm();
    $held = holdApplication($this, cv());
    $disk = Mockery::mock(Storage::disk('local'))->makePartial();
    $disk->shouldReceive('readStream')->andReturnNull();
    Storage::set('local', $disk);

    $this->actingAs($this->user)
        ->post(cp_route('riffraff.store', ['id' => $held['id']]))
        ->assertServerError();

    expect(heldFiles())->toHaveCount(1)
        ->and(File::files(base_path('content/riffraff')))->toHaveCount(1)
        ->and(Form::find('vacancy')->submissions())->toBeEmpty();
});

it('says on the review page that the file is kept', function (): void {
    vacancyForm();
    $held = holdApplication($this, cv());

    $this->actingAs($this->user)
        ->get(cp_route('riffraff.show', ['id' => $held['id']]))
        ->assertOk()
        ->assertSee('Files kept with this submission: 1.');
});

it('leaves the review page alone when no file was sent', function (): void {
    vacancyForm();
    $held = holdApplication($this, null);

    $this->actingAs($this->user)
        ->get(cp_route('riffraff.show', ['id' => $held['id']]))
        ->assertOk()
        ->assertDontSee('Files kept with this submission');
});

it('does not keep a file the visitor only named', function (array $field, string $value): void {
    Log::spy();
    vacancyForm($field);
    Storage::disk('local')->put('private.txt', 'not theirs');
    Storage::disk('local')->put('statamic/file-uploads/someone-else/cv.pdf', 'not theirs');
    Storage::disk('local')->put('statamic/form-uploads/someone-else/cv/cv.pdf', 'not theirs');
    Storage::disk('cvs')->put('cv.pdf', 'not theirs');

    $submission = Form::find('vacancy')->makeSubmission()->data(['cv' => $value]);

    expect(HeldUploads::keep($submission))->toBeEmpty()
        ->and(heldFiles())->toBeEmpty();

    Log::shouldHaveReceived('warning')->once();
})->with([
    'a path upwards' => [['type' => 'files'], '../../private.txt'],
    'another temporary upload' => [['type' => 'files'], 'someone-else/cv.pdf'],
    'another submission\'s upload' => [['type' => 'files'], 'someone-else/cv/cv.pdf'],
    'a file in the asset container' => [['type' => 'assets', 'container' => 'cvs'], 'cv.pdf'],
]);

it('keeps only the file sent when a file name is typed next to it', function (string $type): void {
    vacancyForm(['type' => $type, 'container' => 'cvs']);
    Storage::disk('cvs')->put('private.pdf', 'not theirs');
    Storage::disk('local')->put('statamic/file-uploads/private.pdf', 'not theirs');

    holdApplication($this, [cv(), 'private.pdf']);

    expect(heldFiles())->toHaveCount(1)
        ->and(Storage::disk('local')->get(heldFiles()[0]))->toBe('ten years of joinery');
})->with(['assets', 'files']);

it('keeps a file with two dots in its name', function (): void {
    vacancyForm();
    holdApplication($this, cv('final..cv.pdf'));

    expect(heldFiles())->toHaveCount(1);
});

it('checks each submission once', function (): void {
    $listeners = array_filter(
        Event::getRawListeners()[FormSubmitted::class] ?? [],
        fn (mixed $listener): bool => $listener === FormSubmittedListener::class,
    );

    expect($listeners)->toHaveCount(1);
});

it('still holds a submission when the upload disk fails', function (): void {
    Log::spy();
    vacancyForm();
    $submission = Form::find('vacancy')->makeSubmission()->data(['cv' => 'cv.pdf']);
    Storage::shouldReceive('disk')->andThrow(new RuntimeException('disk unavailable'));

    expect(HeldUploads::keep($submission))->toBeEmpty();

    Log::shouldHaveReceived('warning')->once();
});
