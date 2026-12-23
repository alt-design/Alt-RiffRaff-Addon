<?php

declare(strict_types=1);

namespace AltDesign\RiffRaff\Support;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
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
        return self::fields($submission->form())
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
        $folder = sys_get_temp_dir() . '/riffraff-' . Str::random(16);
        File::makeDirectory($folder, 0700);

        try {
            $files = collect($uploads)
                ->map(fn (array $paths): array => self::uploadedFiles($paths, $folder))
                ->filter()
                ->all();

            $values = $submission->uploadFiles($files);
        } finally {
            File::deleteDirectory($folder);
        }

        $submission->merge($submission->form()->blueprint()->fields()
            ->only(array_keys($values))
            ->addValues($values)
            ->process()
            ->values());
    }

    public static function delete(string $submissionId): void
    {
        self::disk()->deleteDirectory(self::folder($submissionId));
    }

    /**
     * @return array<int, string>
     */
    public static function fieldHandles(Form $form): array
    {
        return self::fields($form)->keys()->all();
    }

    /**
     * @return Collection<string, Field>
     */
    private static function fields(Form $form): Collection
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
        $copy = implode('/', [self::folder($submission->id()), $field->handle(), $index, Str::random(16), basename($value)]);

        if (rescue(fn (): bool => self::wasUploaded($submission, $field, $value) && self::copy($field, $value, $copy), false)) {
            return $copy;
        }

        Log::warning('RiffRaff could not keep a file sent with a held form submission', [
            'form' => $submission->form()->handle(),
            'field' => $field->handle(),
        ]);

        return null;
    }

    /**
     * Whether a value came from a file sent with this submission. Before 6.44 Statamic
     * accepts a file name typed into an upload field, which could name anyone's file.
     */
    private static function wasUploaded(Submission $submission, Field $field, string $value): bool
    {
        if (in_array('..', preg_split('#[\\\\/]#', $value) ?: [], true)) {
            return false;
        }

        if ($field->type() !== 'form_upload') {
            return request()->hasFile($field->handle());
        }

        $folder = $submission->id() . '/' . $field->handle();

        return self::storesAsset($field)
            ? self::disk()->directoryExists(self::temporaryPath($field, $folder))
            : str_starts_with($value, $folder . '/');
    }

    private static function copy(Field $field, string $value, string $copy): bool
    {
        if (self::storesAsset($field)) {
            $stream = Asset::find(self::container($field) . '::' . $value)?->stream();

            return is_resource($stream) && self::disk()->writeStream($copy, $stream);
        }

        $path = self::temporaryPath($field, $value);

        return self::disk()->exists($path) && self::disk()->copy($path, $copy);
    }

    private static function storesAsset(Field $field): bool
    {
        return $field->type() === 'assets' || ($field->type() === 'form_upload' && $field->get('store'));
    }

    private static function container(Field $field): ?string
    {
        return $field->get('container') ?? AssetContainer::all()->first()?->handle();
    }

    private static function temporaryPath(Field $field, string $path): string
    {
        $folder = $field->type() === 'form_upload'
            ? config('statamic.forms.file_uploads_path', 'statamic/form-uploads')
            : config('statamic.system.file_uploads_path', 'statamic/file-uploads');

        return $folder . '/' . $path;
    }

    /**
     * @param  array<int, string>  $paths
     * @return array<int, UploadedFile>
     */
    private static function uploadedFiles(array $paths, string $folder): array
    {
        return collect($paths)
            ->filter(fn (string $path): bool => self::disk()->exists($path))
            ->map(function (string $path) use ($folder): UploadedFile {
                $local = $folder . '/' . Str::random(16);
                File::put($local, self::disk()->readStream($path)
                    ?? throw new RuntimeException('A file kept with a held submission could not be read.'));

                return new UploadedFile($local, basename($path), File::mimeType($local) ?: null, null, true);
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
