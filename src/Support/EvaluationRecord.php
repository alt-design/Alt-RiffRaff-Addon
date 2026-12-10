<?php

declare(strict_types=1);

namespace AltDesign\RiffRaff\Support;

use Statamic\Contracts\Forms\Submission;

/**
 * Keeps the evaluation id RiffRaff returned with a submission that was let
 * through, so a wrong verdict can be reported against it later.
 *
 * The id is stored under an underscore key. Statamic keeps those apart from
 * the submission's fields, so the id is not shown in the control panel and
 * does not reach form emails. Releases of Statamic from before that
 * separation would store it as a field, so there the id is not kept.
 */
class EvaluationRecord
{
    private const KEY = '_riffraff_evaluation_id';

    public static function remember(Submission $submission, int $evaluationId): void
    {
        $submission->set(self::KEY, $evaluationId);

        if ($submission->data()->has(self::KEY)) {
            $submission->data($submission->data()->except(self::KEY)->all());
        }
    }

    public static function recall(Submission $submission): ?int
    {
        return self::fromResponse($submission->get(self::KEY));
    }

    /**
     * An id from an evaluate response, or null when the API sent none, which
     * is what an older API does.
     */
    public static function fromResponse(mixed $value): ?int
    {
        return is_int($value) && $value >= 1 ? $value : null;
    }
}
