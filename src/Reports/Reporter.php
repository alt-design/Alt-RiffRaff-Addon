<?php

declare(strict_types=1);

namespace AltDesign\RiffRaff\Reports;

use AltDesign\RiffRaff\Support\RiffRaff;
use AltDesign\RiffRaff\Support\SignInRefused;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Tells RiffRaff that one of its verdicts was wrong. A failure comes back as a
 * result rather than an exception, so a caller that has already done its own
 * work, such as releasing a held submission, is never stopped by it.
 */
class Reporter
{
    private const MAX_CONTENT_LENGTH = 20000;

    private const MAX_REASON_LENGTH = 300;

    /**
     * The token to report with, or the failure that stops anything being
     * reported. A caller reporting several submissions fetches it once.
     */
    public static function token(): string|ReportResult
    {
        try {
            $token = RiffRaff::token();
        } catch (SignInRefused $refusal) {
            return ReportResult::failed('RiffRaff refused to sign this site in. RiffRaff said: ' . $refusal->getMessage(), stops: true);
        } catch (ConnectionException) {
            return ReportResult::failed('RiffRaff could not be reached, so the report was not sent. Try again in a moment.', stops: true);
        }

        if ($token === null || $token === '') {
            return ReportResult::failed('This site is not connected to RiffRaff. Run php please riffraff:connect "Site name" to connect it.', stops: true);
        }

        return $token;
    }

    /**
     * @param  int|null  $evaluationId  The id RiffRaff returned when it scored the submission, if it did.
     * @param  string  $content  The content string that was sent to be scored.
     * @param  string|null  $token  A token from token(), to avoid signing in again.
     */
    public static function report(Verdict $verdict, ?int $evaluationId, string $content, ?string $token = null): ReportResult
    {
        $payload = ['type' => $verdict->value];

        if ($evaluationId !== null) {
            $payload['evaluation_id'] = $evaluationId;
        }

        if (trim($content) !== '') {
            $payload['content'] = mb_substr($content, 0, self::MAX_CONTENT_LENGTH);
        }

        if ($evaluationId === null && ! isset($payload['content'])) {
            return ReportResult::failed('There was nothing to report: the submission has no text and RiffRaff did not give it an id.');
        }

        $token ??= self::token();

        if ($token instanceof ReportResult) {
            return $token;
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ])
                ->timeout(RiffRaff::TIMEOUT_SECONDS)
                ->post(RiffRaff::url('api_report_path', '/api/report'), $payload);
        } catch (ConnectionException) {
            return ReportResult::failed('RiffRaff could not be reached, so the report was not sent. Try again in a moment.', stops: true);
        }

        return self::interpret($response);
    }

    private static function interpret(Response $response): ReportResult
    {
        if ($response->successful()) {
            return ReportResult::accepted(
                self::text($response->json('evaluation')),
                self::text($response->json('shared_learning')),
            );
        }

        return ReportResult::failed(match ($response->status()) {
            401 => 'RiffRaff does not accept this site\'s key. Run php please riffraff:status to check it.',
            404 => 'RiffRaff could not find the check this submission came from, so nothing was recorded. It may belong to another team.',
            422 => 'RiffRaff did not accept the report. ' . self::reason($response),
            429 => 'RiffRaff limits reports to 30 a minute. Try again shortly.',
            default => 'RiffRaff answered with HTTP status ' . $response->status() . '.',
        }, stops: in_array($response->status(), [401, 429], true));
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function reason(Response $response): string
    {
        $message = $response->json('message');

        return is_string($message) ? Str::limit(trim($message), self::MAX_REASON_LENGTH) : '';
    }
}
