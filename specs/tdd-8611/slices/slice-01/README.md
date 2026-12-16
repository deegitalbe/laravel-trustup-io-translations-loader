# Slice 1: An app loads its translations while the source may be unavailable

## Covered ACs

- **AC-1**: a failed or empty fetch stores nothing (main cache key, disk file, instance) and a later call asks the source again once the marker expires
- **AC-2**: during an outage, the last good bundle (fallback cache or fallback disk file) is served; without one, `[]` is served for that call only
- **AC-3**: after a request or queue job that served degraded translations, the translator's loaded groups are cleared so the next one reloads them

## Dependencies

None.

## Objective

`Deegitalbe\LaravelTrustupIoTranslationsLoader\LaravelTrustupIoTranslations` stores a bundle (main cache key `trustup-io-translations-loader.cache.key`, disk file `<disk.file_name>.json`) only after a successful, non-empty answer from `<url>/<app_name>/translations.json`.

On failure:
- it stores nothing and keeps nothing on the instance;
- `get()` returns the fallback (`<cache.key>-fallback` in cache mode, `<disk.file_name>-fallback.json` in disk mode) or `[]`;
- it puts a marker `<cache.key>-retry-after` in the cache for 60 s, and no call to the source is made while the marker exists;
- it sets `LaravelTrustupIoTranslations::$servedDegradedTranslations = true`.

A new invokable listener `ForgetDegradedTranslations` is registered in the service provider on the event names `Laravel\Octane\Events\RequestTerminated`, `Illuminate\Queue\Events\JobProcessed` and `Illuminate\Queue\Events\JobFailed`. When the flag is set, it resets the flag and calls `setLoaded([])` on the translator: from `$event->sandbox` when the event has one (Octane), otherwise from `app()`.

`load()` keeps its signature `load(): array`: fetch, or the fallback when the fetch fails. `setForUnitTests()`, `refresh()` and the config file do not change.

Code style: the existing file's style (spaces inside `if ( ... )`, no `declare(strict_types=1)`, typed return values on new methods). Only one comment is added, on `fetchUnlessThrottled()`: the 2 s timeout per text group is the reason for the marker.

## Files

- `src/LaravelTrustupIoTranslations.php` (modified):
  - new `fetch(): ?array`, holding the current HTTP call and fallback writes, returning `null` on no response, a non-2xx answer or an empty or non-array body;
  - new `fetchUnlessThrottled(): ?array`, `degraded(): array`, `previousTranslations(): array`, `getRetryMarkerKey(): string` and `public static bool $servedDegradedTranslations = false`;
  - `setViaCache()` and `setViaDisk()` store only on success and ignore a stored empty bundle;
  - `get()` returns `$this->translations ?? $this->degraded()`;
  - `load()` becomes `fetch() ?? previousTranslations()`.
- `src/Listeners/ForgetDegradedTranslations.php` (new) — invokable-style listener with `handle(object $event): void`.
- `src/LaravelTrustupIoTranslationsLoaderServiceProvider.php` (modified) — `packageBooted()` registers the listener on the three event names with `Illuminate\Support\Facades\Event::listen`. Octane is not a dependency: use the class name as a string.
- `tests/TranslationsTest.php` (modified) — AC-1 and AC-2 scenarios, reusing `fakeApiResponse()`, `fakeApiFailure()`, `sampleTranslations()` and `freshInstance()`. Add a `fakeApiEmpty()` helper (200 with `[]`) and a timeout case (`Http::fake` throwing `ConnectionException`).
- `tests/DegradedTranslationsTest.php` (new) — AC-3 scenarios.
- `.changeset/tdd-8611.md` (new) — `"@deegitalbe/laravel-trustup-io-translations-loader": patch`. Read the package name from `package.json`. Summary: "Never cache or keep a failed translations load".

## Expected tests

Cache mode (`cache.enabled` true, `disk.enabled` false):
- **Nominal:** the source answers → `setViaCache()` stores the bundle under the main key, `get()` returns it, and no retry marker exists.
- **Failure with a fallback:**
  - Given a fallback bundle in cache and the source failing (500), when `get()` runs, then it returns the fallback.
  - The main key is absent, `$translations` on the instance is null, and the retry marker exists.
- **Failure without a fallback:** the source fails and no fallback exists → `get()` returns `[]` and the main key is absent.
- **Timeout:** the fake throws `ConnectionException` → same as failure (nothing stored, marker set).
- **Empty answer:** the source answers 200 with `[]` → treated as a failure, the main key is absent.
- **Throttle:** after a failure, a second `get()` on a fresh instance within 60 s makes no HTTP call (`Http::assertSentCount(1)`) and returns the fallback.
- **Recovery:**
  - Given a failure, when the marker is cleared (`Cache::forget`, or time travelled past 60 s) and the source answers, then a fresh instance's `get()` returns the new bundle.
  - The main key is stored.
- **Stored empty bundle:** given an empty array already stored under the main key (the state left by the old version), when `get()` runs and the source answers, then it fetches and returns the new bundle.

Disk mode (`disk.enabled` true):
- **Nominal:** the bundle is written to `<file_name>.json`.
- **Failure:** the main disk file is not written, the fallback disk file is returned, and the marker is set.
- **Stored empty file:** a `<file_name>.json` holding `[]` is ignored and the source is fetched.

`load()` regression: the existing tests of `load()` (fetch, fallback from cache, fallback from disk, `[]` without fallback) still pass unchanged.

Listener (`tests/DegradedTranslationsTest.php`):
- **Degraded:**
  - Given `$servedDegradedTranslations` true and the translator holding a loaded group (`app('translator')->get('messages.welcome')` after a successful load), when `Event::dispatch('Laravel\Octane\Events\RequestTerminated', [$event])` runs with an object whose `sandbox` is `app()`, then the translator reloads the group on the next `get()`.
  - Assert by changing the faked bundle, or by checking `setLoaded` cleared the groups through a second `trans()` returning the new text.
  - The flag is reset to false.
- **Not degraded:** the flag is false → the translator's loaded groups are kept: `trans()` still returns the old text after the faked bundle changes.
- **Queue:** the same as Degraded, dispatching `new JobProcessed('sync', $job)` with a mocked `Illuminate\Contracts\Queue\Job`.
- **Integration:** with the source failing, `trans('messages.welcome')` returns the key. The source recovers, the marker is cleared, the listener fires, and `trans('messages.welcome')` returns 'Bienvenue' in the same process.

Every test resets `LaravelTrustupIoTranslations::$servedDegradedTranslations = false` in `beforeEach`.

`set()` routes to `setForUnitTests()` under `runningUnitTests()`: call `setViaCache()` / `setViaDisk()` directly, as the existing `describe('setViaCache')` tests do. For `get()` and `trans()` scenarios, set `tests.fetch`, or mock `app()->runningUnitTests()` the way `tests/OfflineTestsTest.php` and the existing `translation integration via trans()` tests do. Read those tests first and follow their mechanism.

## Verification

- [ ] `./cli run cli vendor/bin/pest` — all tests pass
- [ ] `./cli run cli vendor/bin/pest --coverage` — new code covered
