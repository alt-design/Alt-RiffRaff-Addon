<?php

declare(strict_types=1);

namespace AltDesign\RiffRaff\Support;

use Illuminate\Support\Arr;

/**
 * Builds the content string RiffRaff scores, so a verdict reported afterwards
 * sends the same text that was evaluated.
 */
class SubmissionContent
{
    /**
     * The fields that are scored: everything the visitor submitted except null
     * values and the excluded fields.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $excludedFields
     * @return array<string, mixed>
     */
    public static function fields(array $data, array $excludedFields): array
    {
        $present = array_filter($data, fn ($item): bool => $item !== null);

        return Arr::except($present, $excludedFields);
    }

    /**
     * @param  array<string, mixed>  $fields  The result of fields().
     */
    public static function text(array $fields): string
    {
        return array_reduce($fields, function (string $carry, string|array $item): string {
            if (is_array($item)) {
                return $carry;
            }

            return $carry . ' ' . $item;
        }, '');
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $excludedFields
     */
    public static function build(array $data, array $excludedFields): string
    {
        return self::text(self::fields($data, $excludedFields));
    }

    /**
     * The configured excluded fields plus the form's honeypot field.
     *
     * @return array<int, string>
     */
    public static function excludedFields(mixed $honeypot): array
    {
        $excluded = (array) config('alt-riffraff.excluded_content_fields', []);

        if (is_string($honeypot) && $honeypot !== '') {
            $excluded[] = $honeypot;
        }

        return array_values(array_unique($excluded));
    }
}
