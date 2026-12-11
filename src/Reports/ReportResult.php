<?php

declare(strict_types=1);

namespace AltDesign\RiffRaff\Reports;

/**
 * What came of reporting a verdict to RiffRaff, in words a site owner can read.
 */
final class ReportResult
{
    private const EVALUATION = [
        'recorded' => 'RiffRaff has recorded your report.',
        'matches_verdict' => 'RiffRaff already agreed, so nothing was changed.',
        'already_reported' => 'This had already been reported.',
    ];

    private const SHARED_LEARNING = [
        'stored' => 'The message was added to shared learning.',
        'removed' => 'The message was removed from shared learning.',
        'duplicate' => 'The message was already in shared learning.',
        'too_short' => 'The message was too short for shared learning, so it was not added.',
        'limit_reached' => 'Shared learning has reached its limit, so the message was not added.',
        'no_content' => 'No message was sent, so shared learning was not changed.',
        'off' => 'Shared learning is turned off for your team, so the message was not kept.',
    ];

    /**
     * @param  bool  $stops  Whether trying the next submission would fail the same way.
     */
    private function __construct(
        public readonly bool $reported,
        public readonly string $summary,
        public readonly bool $stops = false,
    ) {}

    public static function accepted(?string $evaluation, ?string $sharedLearning): self
    {
        $sentences = array_filter([
            self::EVALUATION[$evaluation] ?? null,
            self::SHARED_LEARNING[$sharedLearning] ?? null,
        ]);

        return new self(true, $sentences === [] ? 'RiffRaff accepted the report.' : implode(' ', $sentences));
    }

    public static function failed(string $reason, bool $stops = false): self
    {
        return new self(false, $reason, $stops);
    }
}
