# Plan : Never keep a failed translations load

## Summary

The loader stores a successful fetch only: the main cache key, and the disk file in disk mode, are written only after a non-empty answer from the translation source. A failed fetch serves the last good bundle (the existing fallback) without storing it, and sets a 60-second marker so the source is asked at most once a minute while it fails. Long-running processes (Octane requests, queue jobs) clear the translator's loaded groups after any request or job that was served degraded translations, so the next one reloads them.

## Approach

Settled design, no approaches step. Retry at most once a minute and clearing the translator after a degraded Octane request were decided by the operator on 2026-12-16 (option A, clear only after a degraded request, not after every request).

## Existing code reused

-   `src/LaravelTrustupIoTranslations.php` — fallback cache key and fallback disk file, already written on every successful fetch and read by `loadPreviouslyCachedTranslations()` / `loadPreviouslyDiskTranslations()`
-   `src/LaravelTrustupIoTranslationsLoaderServiceProvider.php` — `packageRegistered()`, where the package already hooks into the container
-   `tests/TranslationsTest.php` — `fakeApiResponse()`, `fakeApiFailure()`, `sampleTranslations()`, `freshInstance()` helpers and the `beforeEach` config

## File structure

-   `src/LaravelTrustupIoTranslations.php` (modified) — fetch, store only on success, throttle retries, flag degraded service
-   `src/Listeners/ForgetDegradedTranslations.php` (new) — invokable listener: clears the translator's loaded groups after a request or job that was served degraded translations
-   `src/LaravelTrustupIoTranslationsLoaderServiceProvider.php` (modified) — registers the listener on Octane `RequestTerminated` and queue `JobProcessed` / `JobFailed` by event name (Octane is not a dependency)
-   `tests/TranslationsTest.php` (modified) — scenarios of the three ACs
-   `tests/DegradedTranslationsTest.php` (new) — listener scenarios (AC-3)
-   `.changeset/tdd-8611.md` (new) — patch

## Sketch

Flow, from the translator asking for a group to the effect:

1. `LaravelTrustupIoTranslationsLoader::loadPaths()` calls `getTranslations()`, which calls `LaravelTrustupIoTranslations::get()`.
2. `get()` returns the kept bundle, or calls `set()`. `set()` picks disk or cache mode as today.
3. `setViaCache()` / `setViaDisk()` read the stored bundle. When it is missing, expired or empty, they call `fetchUnlessThrottled()` (AC-1).
4. Success: the bundle is stored for the usual duration and kept on the instance. `fetch()` already wrote the fallback.
5. Failure: nothing is stored or kept. `get()` returns `degraded()`, the last good bundle or `[]` (AC-2), and flags the process (AC-3).
6. At the end of the Octane request or queue job, `ForgetDegradedTranslations` clears the translator's loaded groups if the flag is set, then resets it (AC-3).

```php
// src/LaravelTrustupIoTranslations.php
public static bool $servedDegradedTranslations = false;

public function getRetryMarkerKey(): string
{
    return $this->getCacheKey().'-retry-after';
}

public function get()
{
    if ( is_array($this->translations) ) {
        return $this->translations;
    }

    $this->set();

    return $this->translations ?? $this->degraded();
}

public function setViaCache(): void
{
    $cached = Cache::get($this->getCacheKey());
    if ( is_array($cached) && $cached !== [] ) {
        $this->translations = $cached;
        return;
    }

    $fetched = $this->fetchUnlessThrottled();
    if ( $fetched === null ) {
        return;
    }

    Cache::put($this->getCacheKey(), $fetched, $this->getCacheDuration());
    $this->translations = $fetched;
}

public function setViaDisk(): void
{
    if ( $this->getStorage()->exists($this->getDiskFileName()) ) {
        // expiry check unchanged
        $stored = json_decode($this->getStorage()->get($this->getDiskFileName()), true);
        if ( is_array($stored) && $stored !== [] ) {
            $this->translations = $stored;
            return;
        }
    }

    $fetched = $this->fetchUnlessThrottled();
    if ( $fetched === null ) {
        return;
    }

    $this->getStorage()->put($this->getDiskFileName(), json_encode($fetched));
    $this->translations = $fetched;
}

// Without caching the failure, every text group of every page would wait for the 2 s timeout while the source is down.
public function fetchUnlessThrottled(): ?array
{
    if ( Cache::has($this->getRetryMarkerKey()) ) {
        return null;
    }

    $fetched = $this->fetch();
    if ( $fetched === null ) {
        Cache::put($this->getRetryMarkerKey(), true, 60);
    }

    return $fetched;
}

public function fetch(): ?array
{
    $response = rescue(fn () => Http::withHeaders([
            'X-Server-Authorization' => env('TRUSTUP_SERVER_AUTHORIZATION'),
        ])
        ->timeout(2)
        ->get(config('trustup-io-translations-loader.url').'/'.config('trustup-io-translations-loader.app_name').'/translations.json'));

    if ( ! $response || ! $response->ok() || ! is_array($response->json()) || $response->json() === [] ) {
        report(new Exception('Could not load translations from TrustUp.IO'));
        return null;
    }

    if ( $this->diskIsEnabled() ) {
        $this->getStorage()->put($this->getFallbackDiskFileName(), json_encode($response->json()));
    }

    if ( $this->cacheIsEnabled() ) {
        Cache::forever($this->getFallbackCacheKey(), $response->json());
    }

    return $response->json();
}

public function load(): array
{
    return $this->fetch() ?? $this->previousTranslations();
}

public function degraded(): array
{
    static::$servedDegradedTranslations = true;

    return $this->previousTranslations();
}

public function previousTranslations(): array
{
    if ( $this->diskIsEnabled() ) {
        return $this->loadPreviouslyDiskTranslations();
    }

    if ( $this->cacheIsEnabled() ) {
        return $this->loadPreviouslyCachedTranslations();
    }

    return [];
}
```

```php
// src/Listeners/ForgetDegradedTranslations.php
namespace Deegitalbe\LaravelTrustupIoTranslationsLoader\Listeners;

use Deegitalbe\LaravelTrustupIoTranslationsLoader\LaravelTrustupIoTranslations;

class ForgetDegradedTranslations
{
    public function handle(object $event): void
    {
        if ( ! LaravelTrustupIoTranslations::$servedDegradedTranslations ) {
            return;
        }

        LaravelTrustupIoTranslations::$servedDegradedTranslations = false;

        $container = $event->sandbox ?? app();
        $container->make('translator')->setLoaded([]);
    }
}
```

```php
// src/LaravelTrustupIoTranslationsLoaderServiceProvider.php, in packageBooted()
foreach ( ['Laravel\Octane\Events\RequestTerminated', JobProcessed::class, JobFailed::class] as $event ) {
    Event::listen($event, ForgetDegradedTranslations::class);
}
```

`setForUnitTests()`, `refresh()`, `LaravelTrustupIoTranslationsLoader` and the config are unchanged.

## Slices overview

| Slice | Use case | ACs | Depends on |
| ----- | -------- | --- | ---------- |
| slice-01 | An app loads its translations while the source may be unavailable | AC-1, AC-2, AC-3 | None |

## Coverage matrix

| AC  | Slice(s) |
| --- | -------- |
| AC-1 | slice-01 |
| AC-2 | slice-01 |
| AC-3 | slice-01 |

## Architectural decisions

| Decision | Alternative rejected | Reason |
| -------- | -------------------- | ------ |
| At most one call to the source per minute while it fails (cache marker, 60 s) | Retry on every call | Operator decision: every text group of every page would wait the 2 s timeout during an outage |
| Clear the translator's loaded groups only after a request or job that served degraded translations | Clear after every request | Operator decision (option A): no cost while the source answers; clearing every request rereads the full bundle each time |
| Process-level flag in a static property | Container binding | The loader instance is created per call (`app(LaravelTrustupIoTranslations::class)` with no binding), and the Octane sandbox is a per-request clone, so only a static survives to the terminate event; one request runs at a time per worker |
| Listen to the Octane event by its class name string | Require `laravel/octane` | Most consumers do not use Octane; the listener never fires there |
| Queue `JobProcessed` / `JobFailed` covered with the same listener | Octane only | AC-3 is about any long-running process; queue workers keep the translator the same way |
| An empty answer from the source counts as a failure | Store it | Spec edge case: an empty bundle is never kept |
| `load()` keeps its public signature (fetch or fallback) | Remove it | Public method of a published package; consumers or their tests may call it |
