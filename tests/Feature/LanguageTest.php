<?php

use Illuminate\Support\Facades\DB;
use Orboni\Bagisto\Payment\Orboni;
use Orboni\Bagisto\Tests\OrboniTestCase;

require_once __DIR__.'/../OrboniTestCase.php';

uses(OrboniTestCase::class);

/** Each string's key and its :placeholders, sorted. */
function orboniLanguageShape(array $strings, string $prefix = ''): array
{
    $shape = [];
    foreach ($strings as $key => $value) {
        if (is_array($value)) {
            $shape += orboniLanguageShape($value, "{$prefix}{$key}.");

            continue;
        }
        preg_match_all('/:[a-z]+/', $value, $names);
        sort($names[0]);
        $shape["{$prefix}{$key}"] = implode(',', $names[0]);
    }

    return $shape;
}

it('has every English string in each of Bagisto’s languages, with the same placeholders', function () {
    $folder = dirname(__DIR__, 2).'/src/Resources/lang';
    $english = orboniLanguageShape(require "{$folder}/en/app.php");
    $languages = array_map('basename', glob("{$folder}/*", GLOB_ONLYDIR));

    expect($languages)->toEqualCanonicalizing([
        'ar', 'bn', 'ca', 'de', 'en', 'es', 'fa', 'fr', 'he', 'hi_IN', 'id', 'it',
        'ja', 'nl', 'pl', 'pt_BR', 'ro', 'ru', 'sin', 'sw', 'tr', 'uk', 'zh_CN',
    ]);

    foreach ($languages as $language) {
        expect(orboniLanguageShape(require "{$folder}/{$language}/app.php"))->toBe($english, $language);
    }
});

/** A row of the store's settings for the method, in German, as its settings page saves it. */
function orboniGermanSetting(string $field, string $value): void
{
    DB::table('core_config')->insert([
        'code' => "sales.payment_methods.orboni.{$field}",
        'value' => $value,
        'channel_code' => core()->getRequestedChannelCode(),
        'locale_code' => 'de',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('names the method in the buyer’s language while the store has written no name of its own', function () {
    app()->setLocale('de');
    $method = app(Orboni::class);

    expect($method->getTitle())->toBe(trans('orboni::app.title', [], 'de'))
        ->and($method->getTitle())->not->toBe(trans('orboni::app.title', [], 'en'))
        ->and($method->getDescription())->toBe(trans('orboni::app.description', [], 'de'));
});

it('takes a settings page saved untouched, with the English default, for no name of the store’s own', function () {
    app()->setLocale('de');
    orboniGermanSetting('title', config('payment_methods.orboni.title'));
    orboniGermanSetting('description', config('payment_methods.orboni.description'));
    $method = app(Orboni::class);

    expect($method->getTitle())->toBe(trans('orboni::app.title', [], 'de'))
        ->and($method->getDescription())->toBe(trans('orboni::app.description', [], 'de'));
});

it('shows the name and description the store wrote', function () {
    app()->setLocale('de');
    orboniGermanSetting('title', 'Krypto im Laden');
    orboniGermanSetting('description', 'Bitte im nächsten Schritt bezahlen.');
    $method = app(Orboni::class);

    expect($method->getTitle())->toBe('Krypto im Laden')
        ->and($method->getDescription())->toBe('Bitte im nächsten Schritt bezahlen.');
});
