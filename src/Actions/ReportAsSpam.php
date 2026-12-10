<?php

declare(strict_types=1);

namespace AltDesign\RiffRaff\Actions;

use AltDesign\RiffRaff\Reports\Reporter;
use AltDesign\RiffRaff\Reports\ReportResult;
use AltDesign\RiffRaff\Reports\Verdict;
use AltDesign\RiffRaff\Support\EvaluationRecord;
use AltDesign\RiffRaff\Support\SubmissionContent;
use Exception;
use Illuminate\Support\Collection;
use Statamic\Actions\Action;
use Statamic\Contracts\Forms\Submission;

/**
 * Tells RiffRaff that a form submission it let through was spam. Held
 * submissions are reported from RiffRaff's own page when they are released.
 */
class ReportAsSpam extends Action
{
    public static function title()
    {
        return 'Report to RiffRaff as spam';
    }

    public function visibleTo($item)
    {
        return $item instanceof Submission;
    }

    public function authorize($user, $item)
    {
        return $user->can('view riffraff') && $user->can('view', $item);
    }

    public function buttonText()
    {
        return 'Report as spam|Report :count as spam';
    }

    public function confirmationText()
    {
        return 'RiffRaff let this submission through. Tell RiffRaff it was spam?|RiffRaff let these :count submissions through. Tell RiffRaff they were spam?';
    }

    public function warningText()
    {
        return 'The text of the submission is sent to RiffRaff. If your team has shared learning turned on, it is kept so similar messages are caught.';
    }

    /**
     * @param  Collection<int, Submission>  $items
     * @param  array<string, mixed>  $values
     * @return array{message: string}
     *
     * @throws Exception When any submission could not be reported.
     */
    public function run($items, $values)
    {
        $results = $items->map(fn (Submission $submission): ReportResult => $this->report($submission));
        $failed = $results->reject(fn (ReportResult $result): bool => $result->reported);

        if ($failed->isNotEmpty()) {
            throw new Exception($this->failureMessage($results, $failed));
        }

        return ['message' => $this->successMessage($results)];
    }

    private function report(Submission $submission): ReportResult
    {
        $content = SubmissionContent::build(
            $submission->data()->all(),
            SubmissionContent::excludedFields($submission->form()->honeypot()),
        );

        return Reporter::report(Verdict::Spam, EvaluationRecord::recall($submission), $content);
    }

    /**
     * @param  Collection<int, ReportResult>  $results
     */
    private function successMessage(Collection $results): string
    {
        $summaries = $results->pluck('summary')->unique()->implode(' ');

        return $results->count() === 1 ? $summaries : $results->count() . ' submissions reported. ' . $summaries;
    }

    /**
     * @param  Collection<int, ReportResult>  $results
     * @param  Collection<int, ReportResult>  $failed
     */
    private function failureMessage(Collection $results, Collection $failed): string
    {
        $reasons = $failed->pluck('summary')->unique()->implode(' ');

        if ($results->count() === 1) {
            return $reasons;
        }

        return ($results->count() - $failed->count()) . ' of ' . $results->count() . ' submissions were reported. ' . $reasons;
    }
}
