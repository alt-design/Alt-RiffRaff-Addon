<?php

declare(strict_types=1);

namespace AltDesign\RiffRaff\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Statamic\Facades\Addon;

class RiffRaff
{
    private const MAX_MESSAGE_LENGTH = 300;

    /**
     * Long enough for a slow answer, short enough that a visitor submitting
     * a form is not left waiting when RiffRaff is unreachable.
     */
    public const TIMEOUT_SECONDS = 10;

    private const ADDON_ID = 'alt-design/alt-riffraff';

    /**
     * The default path covers a config file published before the path was
     * added, since a published config file never gains new keys.
     */
    public static function url(string $pathConfigKey, ?string $defaultPath = null): string
    {
        $base = rtrim((string) config('alt-riffraff.api_base_url'), '/');
        $path = '/' . ltrim((string) config('alt-riffraff.' . $pathConfigKey, $defaultPath), '/');

        return $base . $path;
    }

    /**
     * Whether credentials are present, without contacting RiffRaff.
     */
    public static function isConfigured(): bool
    {
        if (self::apiKey()) {
            return true;
        }

        return self::usesPasswordSignIn();
    }

    /**
     * @throws ConnectionException When RiffRaff cannot be reached to sign in.
     * @throws SignInRefused When RiffRaff refuses the email and password.
     */
    public static function token(): ?string
    {
        if ($apiKey = self::apiKey()) {
            return $apiKey;
        }

        return self::tokenFromLogin();
    }

    /**
     * Whether an email and password are configured, which the addon signs in
     * with on every form submission when no API key is set.
     */
    public static function usesPasswordSignIn(): bool
    {
        return (string) config('alt-riffraff.api_email', '') !== ''
            && (string) config('alt-riffraff.api_password', '') !== '';
    }

    /**
     * The deprecation notice to show while an email and password are
     * configured, or null when they are not.
     */
    public static function passwordSignInWarning(): ?string
    {
        if (! self::usesPasswordSignIn()) {
            return null;
        }

        return 'Signing in with ALT_RIFFRAFF_EMAIL and ALT_RIFFRAFF_PASSWORD is deprecated and RiffRaff is retiring it. '
            . 'Run php please riffraff:connect "Site name" to connect this site with an approved code instead, then remove both variables.';
    }

    /**
     * Resolves the configured API key. The `ALT_RIFFRAFF_API_KEY` environment
     * variable always wins over the value saved against the addon's control
     * panel settings, so a key can be overridden per environment without
     * editing a file that may be committed to version control.
     */
    public static function apiKey(): ?string
    {
        $configured = (string) config('alt-riffraff.api_key', '');

        if ($configured !== '') {
            return $configured;
        }

        return self::apiKeyFromSettings();
    }

    public static function apiKeyFromSettings(): ?string
    {
        $value = self::setting('api_key');

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Whether to send the form sender's IP address with each check. Off unless
     * switched on, so a site upgrading from a release without the option, or
     * with a config file published before it, sends nothing. `ALT_RIFFRAFF_SEND_IP`
     * wins over the control panel setting when it is set.
     */
    public static function sendsSenderIp(): bool
    {
        $configured = config('alt-riffraff.send_ip');

        if ($configured !== null && $configured !== '') {
            return filter_var($configured, FILTER_VALIDATE_BOOLEAN);
        }

        return filter_var(self::setting('send_ip'), FILTER_VALIDATE_BOOLEAN);
    }

    private static function setting(string $handle): mixed
    {
        $addon = Addon::get(self::ADDON_ID);

        if (! $addon || ! method_exists($addon, 'setting')) {
            return null;
        }

        return $addon->setting($handle);
    }

    private static function tokenFromLogin(): ?string
    {
        $email = (string) config('alt-riffraff.api_email', '');
        $password = (string) config('alt-riffraff.api_password', '');

        if (empty($email) || empty($password)) {
            return null;
        }

        $response = Http::withHeaders([
            'Accept' => 'application/json',
        ])->timeout(self::TIMEOUT_SECONDS)->post(self::url('api_authentication_path'), [
            'email' => $email,
            'password' => $password,
        ]);

        if ($response->failed()) {
            throw self::isRefusal($response)
                ? new SignInRefused($response->status(), self::refusalMessage($response))
                : new ConnectionException('RiffRaff answered the sign in with HTTP status ' . $response->status() . '.');
        }

        return $response->json('data');
    }

    /**
     * A server error or a rate limit says nothing about the credentials, so it
     * is treated as RiffRaff being unavailable rather than as a refusal.
     */
    private static function isRefusal(Response $response): bool
    {
        if (in_array($response->status(), [401, 403, 410], true)) {
            return true;
        }

        return $response->status() !== 429
            && $response->status() < 500
            && is_string($response->json('message'));
    }

    private static function refusalMessage(Response $response): string
    {
        $message = $response->json('message');

        if (is_string($message) && trim($message) !== '') {
            return Str::limit(trim($message), self::MAX_MESSAGE_LENGTH);
        }

        return 'RiffRaff answered with HTTP status ' . $response->status() . '.';
    }
}
