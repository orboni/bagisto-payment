<?php

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Orboni\Bagisto\Http\Middleware\KeepSavedSecrets;
use Orboni\Bagisto\Settings;
use Orboni\Bagisto\Tests\OrboniTestCase;
use Webkul\User\Models\Admin;

require_once __DIR__.'/../OrboniTestCase.php';

uses(OrboniTestCase::class);

function saveOrboniSettings(OrboniTestCase $test, array $fields)
{
    return $test->actingAs(Admin::factory()->create(), 'admin')
        ->from(route('admin.configuration.index', ['sales', 'payment_methods']))
        ->post(route('admin.configuration.store', ['sales', 'payment_methods']), [
            'locale' => 'en',
            'channel' => core()->getCurrentChannelCode(),
            'sales' => ['payment_methods' => ['orboni' => ['active' => '1', 'title' => 'Crypto', 'sort' => '5', ...$fields]]],
        ]);
}

function savedOrboniSetting(string $field): ?string
{
    return DB::table('core_config')->where('code', 'sales.payment_methods.orboni.'.$field)->value('value');
}

it('saves the secrets encrypted', function () {
    $key = 'sk_live_'.str_repeat('a', 32);
    $secret = 'whsec_'.str_repeat('b', 32);

    saveOrboniSettings($this, ['secret_key' => " $key\n", 'webhook_secret' => $secret])->assertSessionHasNoErrors();

    expect(savedOrboniSetting('secret_key'))->not->toContain($key)
        ->and(savedOrboniSetting('webhook_secret'))->not->toContain($secret)
        ->and(Crypt::decryptString(savedOrboniSetting('secret_key')))->toBe($key)
        ->and(Settings::secretKey())->toBe($key)
        ->and(Settings::webhookSecret())->toBe($secret);
});

it('keeps the saved secrets when the fields come back empty', function () {
    $before = [savedOrboniSetting('secret_key'), savedOrboniSetting('webhook_secret')];

    saveOrboniSettings($this, ['secret_key' => '', 'webhook_secret' => ''])->assertSessionHasNoErrors();

    expect([savedOrboniSetting('secret_key'), savedOrboniSetting('webhook_secret')])->toBe($before)
        ->and(Settings::secretKey())->toBe(OrboniTestCase::SECRET_KEY);
});

it('refuses a wrong secret and keeps neither field in the session', function () {
    $secret = 'whsec_'.str_repeat('c', 32);

    $response = saveOrboniSettings($this, ['secret_key' => 'pk_live_not_a_secret', 'webhook_secret' => $secret]);

    $response->assertSessionHasErrors(['sales.payment_methods.orboni.secret_key' => trans('orboni::app.admin.bad-secret-key')]);
    expect((string) json_encode(session()->all()))->not->toContain($secret)->not->toContain('pk_live_not_a_secret')
        ->and(Settings::secretKey())->toBe(OrboniTestCase::SECRET_KEY)
        ->and(Settings::webhookSecret())->toBe(OrboniTestCase::WEBHOOK_SECRET);
});

it('still reads the secrets version 1.0.0 saved as they were, and its migration encrypts them', function () {
    $this->setConfig([
        'sales.payment_methods.orboni.secret_key' => OrboniTestCase::SECRET_KEY,
        'sales.payment_methods.orboni.webhook_secret' => OrboniTestCase::WEBHOOK_SECRET,
    ]);
    expect(Settings::secretKey())->toBe(OrboniTestCase::SECRET_KEY)
        ->and(Settings::webhookSecret())->toBe(OrboniTestCase::WEBHOOK_SECRET);

    $migration = require __DIR__.'/../../src/Database/Migrations/2026_11_29_000000_encrypt_orboni_secrets.php';
    $migration->up();
    expect(Crypt::decryptString(savedOrboniSetting('secret_key')))->toBe(OrboniTestCase::SECRET_KEY)
        ->and(Crypt::decryptString(savedOrboniSetting('webhook_secret')))->toBe(OrboniTestCase::WEBHOOK_SECRET);

    $migration->down();
    expect(savedOrboniSetting('secret_key'))->toBe(OrboniTestCase::SECRET_KEY);
});

it('touches no other page', function () {
    $this->actingAs(Admin::factory()->create(), 'admin')->get(route('admin.configuration.index', ['sales', 'payment_methods']))->assertOk();

    expect(request()->route()->gatherMiddleware())->not->toContain(KeepSavedSecrets::class);
});
