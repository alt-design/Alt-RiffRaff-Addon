<?php

declare(strict_types=1);

use AltDesign\RiffRaff\Support\RiffRaff;
use Illuminate\Support\Facades\File;
use Statamic\Facades\Addon;
use Statamic\Facades\User;

beforeEach(function (): void {
    config([
        'alt-riffraff.api_key' => '',
        'alt-riffraff.api_email' => '',
        'alt-riffraff.api_password' => '',
    ]);
});

afterEach(function (): void {
    File::delete(resource_path('addons/alt-riffraff.yaml'));
});

it('registers a settings blueprint so the api key can be managed in the control panel', function (): void {
    $addon = Addon::get('alt-design/alt-riffraff');

    expect($addon)->not->toBeNull()
        ->and($addon->hasSettingsBlueprint())->toBeTrue();
});

it('falls back to the control panel setting when no environment key is configured', function (): void {
    Addon::get('alt-design/alt-riffraff')->settings()->set(['api_key' => 'from-settings'])->save();

    expect(RiffRaff::apiKey())->toBe('from-settings');
});

it('prefers the environment variable over the control panel setting', function (): void {
    Addon::get('alt-design/alt-riffraff')->settings()->set(['api_key' => 'from-settings'])->save();

    config(['alt-riffraff.api_key' => 'from-env']);

    expect(RiffRaff::apiKey())->toBe('from-env');
});

it('returns null when neither the environment nor the control panel setting has a key', function (): void {
    expect(RiffRaff::apiKey())->toBeNull();
});

it('renders the addon settings screen in the control panel', function (): void {
    $user = User::make()->makeSuper()->save();

    $this->actingAs($user)
        ->get(cp_route('addons.settings.edit', 'alt-riffraff'))
        ->assertOk();
});

it('saves the api key from the addon settings screen', function (): void {
    $user = User::make()->makeSuper()->save();

    $this->actingAs($user)
        ->patch(cp_route('addons.settings.update', 'alt-riffraff'), ['api_key' => 'saved-from-cp'])
        ->assertOk();

    expect(RiffRaff::apiKey())->toBe('saved-from-cp');
});

it('does not send the sender IP address unless it is switched on', function (): void {
    config(['alt-riffraff.send_ip' => null]);

    expect(RiffRaff::sendsSenderIp())->toBeFalse();
});

it('switches the sender IP address on from the addon settings screen', function (): void {
    config(['alt-riffraff.send_ip' => null]);
    $user = User::make()->makeSuper()->save();

    $this->actingAs($user)
        ->patch(cp_route('addons.settings.update', 'alt-riffraff'), ['send_ip' => true])
        ->assertOk();

    expect(RiffRaff::sendsSenderIp())->toBeTrue();
});

it('says on the addon settings screen that the IP address is personal data', function (): void {
    $blueprint = Addon::get('alt-design/alt-riffraff')->settingsBlueprint();

    expect($blueprint->field('send_ip')->get('instructions'))->toContain('personal data')
        ->and($blueprint->field('send_ip')->get('instructions'))->toContain('privacy notice')
        ->and($blueprint->field('send_ip')->get('default'))->toBeFalse();
});

it('lets the environment variable win over the sender IP address setting', function (mixed $configured, bool $expected): void {
    Addon::get('alt-design/alt-riffraff')->settings()->set(['send_ip' => true])->save();
    config(['alt-riffraff.send_ip' => $configured]);

    expect(RiffRaff::sendsSenderIp())->toBe($expected);
})->with([
    'environment off' => [false, false],
    'environment off as text' => ['false', false],
    'environment on' => [true, true],
    'environment unset' => [null, true],
    'environment empty' => ['', true],
]);
