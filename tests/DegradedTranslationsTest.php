<?php

use Deegitalbe\LaravelTrustupIoTranslationsLoader\LaravelTrustupIoTranslations;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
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

it('keeps the loaded groups after a request that was not degraded', function () {
    Cache::put('trustup-io-translations', bundleSaying('Bienvenue'), 86400);
    expect(trans('messages.welcome'))->toBe('Bienvenue');

    Cache::put('trustup-io-translations', bundleSaying('Salut'), 86400);

    Event::dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => app()]]);

    expect(trans('messages.welcome'))->toBe('Bienvenue');
});

it('clears the loaded groups after a queue job that served degraded translations', function (string $event) {
    Cache::put('trustup-io-translations', bundleSaying('Bienvenue'), 86400);
    expect(trans('messages.welcome'))->toBe('Bienvenue');

    Cache::put('trustup-io-translations', bundleSaying('Salut'), 86400);
    LaravelTrustupIoTranslations::$servedDegradedTranslations = true;

    $job = Mockery::mock(Job::class);
    Event::dispatch($event, [$event === JobFailed::class
        ? new JobFailed('sync', $job, new Exception('boom'))
        : new JobProcessed('sync', $job)]);

    expect(trans('messages.welcome'))->toBe('Salut');
    expect(LaravelTrustupIoTranslations::$servedDegradedTranslations)->toBeFalse();
})->with([JobProcessed::class, JobFailed::class]);

it('shows the translated texts in the same process once the source recovers', function () {
    $url = 'https://translations.trustup.io/test-app/translations.json';
    Http::fake([$url => Http::response(null, 500)]);

    expect(trans('messages.welcome'))->toBe('messages.welcome');

    Http::swap(new HttpFactory());
    Http::fake([$url => Http::response(bundleSaying('Bienvenue'), 200)]);
    Cache::forget('trustup-io-translations-retry-after');

    Event::dispatch('Laravel\Octane\Events\RequestTerminated', [(object) ['sandbox' => app()]]);

    expect(trans('messages.welcome'))->toBe('Bienvenue');
});
