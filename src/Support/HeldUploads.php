<?php

declare(strict_types=1);

namespace AltDesign\RiffRaff\Support;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Statamic\Contracts\Forms\Form;
use Statamic\Contracts\Forms\Submission;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;
use Statamic\Fields\Field;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Keeps the files sent with a held submission.
 *
 * Statamic deletes a submission's uploads as soon as a listener turns it away, so each
 * one is copied first, to the private disk Statamic keeps temporary uploads on. Releasing
 * the submission hands the copies to Statamic's own uploaders, as if just submitted.
 */
class HeldUploads
{
    private const FOLDER = 'riffraff/held';

    private const FIELD_TYPES = ['assets', 'files', 'form_upload'];

    /**
     * Copy the files sent with a submission.
     *
     * @return array<string, array<int, string>> The paths of the copies, by field handle.
     */
    public static function keep(Submission $submission): array
    {
        return self::uploadFields($submission->form())
            ->map(fn (Field $field): array => self::keepField($submission, $field))
            ->filter()
            ->all();
    }

    /**
     * Give a submission its files back.
     *
     * @param  array<string, array<int, string>>  $uploads  The result of keep().
     */
    public static function restore(Submission $submission, array $uploads): void
    {
        $handles = self::uploadFields($submission->form())->keys()->all();

        $files = collect($uploads)
            ->only($handles)
            ->map(fn (array $paths): array => self::uploadedFiles($paths))
            ->filter();

        if ($files->isEmpty()) {
            return;
        }

        try {
            $values = $submission->uploadFiles($files->all());
        } finally {
            $files->flatten()->each(fn (UploadedFile $file): bool => @unlink($file->getPathname()));
        }

        $processed = $submission->form()->blueprint()->fields()
            ->only(array_keys($values))
            ->addValues($values)
            ->process()
            ->values();

        $submission->merge($processed);
    }

    public static function delete(string $submissionId): void
    {
        self::disk()->deleteDirectory(self::folder($submissionId));
    }

    /**
     * @return Collection<string, Field>
     */
    private static function uploadFields(Form $form): Collection
    {
        return $form->blueprint()->fields()->all()
            ->filter(fn (Field $field): bool => in_array($field->type(), self::FIELD_TYPES, true));
    }

    /**
     * @return array<int, string>
     */
    private static function keepField(Submission $submission, Field $field): array
    {
        return collect(Arr::wrap($submission->data()->get($field->handle())))
            ->filter(fn (mixed $value): bool => is_string($value) && $value !== '')
            ->values()
            ->map(fn (string $value, int $index): ?string => self::keepFile($submission, $field, $value, $index))
            ->filter()
            ->values()
            ->all();
    }

    private static function keepFile(Submission $submission, Field $field, string $value, int $index): ?string
    {
        $copy = implode('/', [self::folder($submission->id()), $field->handle(), $index, basename($value)]);
        $stream = self::stream($field, $value);

        if (is_resource($stream) && self::disk()->writeStream($copy, $stream)) {
            return $copy;
        }

        Log::warning('RiffRaff could not keep a file sent with a held form submission', [
            'form' => $submission->form()->handle(),
            'field' => $field->handle(),
        ]);

        return null;
    }

    /**
     * @return resource|null
     */
    private static function stream(Field $field, string $value): mixed
    {
        // As Statamic does before it reads or deletes a temporary upload.
        if (str_contains($value, '..')) {
            return null;
        }

        if ($field->type() === 'assets' || ($field->type() === 'form_upload' && $field->get('store'))) {
            return Asset::find(self::container($field) . '::' . $value)?->stream();
        }

        $path = self::temporaryFolder($field) . '/' . $value;

        return self::disk()->exists($path) ? self::disk()->readStream($path) : null;
    }

    private static function container(Field $field): ?string
    {
        return $field->get('container') ?? AssetContainer::all()->first()?->handle();
    }

    private static function temporaryFolder(Field $field): string
    {
        return $field->type() === 'form_upload'
            ? config('statamic.forms.file_uploads_path', 'statamic/form-uploads')
            : config('statamic.system.file_uploads_path', 'statamic/file-uploads');
    }

    /**
     * @param  array<int, string>  $paths
     * @return array<int, UploadedFile>
     */
    private static function uploadedFiles(array $paths): array
    {
        return collect($paths)
            ->filter(fn (string $path): bool => self::disk()->exists($path))
            ->map(function (string $path): UploadedFile {
                $local = (string) tempnam(sys_get_temp_dir(), 'riffraff-upload');
                file_put_contents($local, self::disk()->readStream($path));

                return new UploadedFile($local, basename($path), self::disk()->mimeType($path) ?: null, null, true);
            })
            ->values()
            ->all();
    }

    private static function folder(string $submissionId): string
    {
        return self::FOLDER . '/' . $submissionId;
    }

    private static function disk(): FilesystemAdapter
    {
        return Storage::disk(config('statamic.system.file_uploads_disk', 'local'));
    }
}
