<?php

use Deegitalbe\LaravelTrustupIoTranslationsLoader\LaravelTrustupIoTranslations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

function bundleSaying(string $welcome): array
{
    return ['fr' => ['messages' => ['welcome' => $welcome]]];
}

beforeEach(function () {
    LaravelTrustupIoTranslations::$servedDegradedTranslations = false;

    config()->set('trustup-io-translations-loader.url', 'https://translations.trustup.io');
    config()->set('trustup-io-translations-loader.app_name', 'test-app');
    config()->set('trustup-io-translations-loader.cache.enabled', true);
    config()->set('trustup-io-translations-loader.cache.key', 'trustup-io-translations');
    config()->set('trustup-io-translations-loader.cache.duration', 86400);
    config()->set('trustup-io-translations-loader.disk.enabled', false);

    Storage::fake('local');
    Cache::flush();
    app()->instance('env', 'production');
    app()->setLocale('fr');
});

it('clears the loaded groups after an Octane request that served degraded translations', function () {
    Cache::put('trustup-io-translations', bundleSaying('Bienvenue'), 86400);
    expect(trans('messages.welcome'))->toBe('Bienvenue');

    Cache::put('trustup-io-translations', bundleSaying('Salut'), 86400);
    LaravelTrustupIoTranslations::$servedDegradedTranslations = true;

    Event::dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => app()]]);

    expect(trans('messages.welcome'))->toBe('Salut');
    expect(LaravelTrustupIoTranslations::$servedDegradedTranslations)->toBeFalse();
});
