# TDD implementation slice slice-01 : An app loads its translations while the source may be unavailable

## Behavior List

1. Cache mode failure serves the fallback and keeps nothing, sets the retry marker - AC-1, AC-2
2. Cache mode nominal stores the bundle, no marker - AC-1
3. Failure without fallback returns [] - AC-2
4. Timeout, empty answer treated as failure - AC-1
5. Throttle and recovery, stored empty bundle ignored - AC-1
6. Disk mode failure, nominal and stored empty file - AC-1, AC-2
7. Listener clears loaded groups after degraded Octane request, queue job; not when not degraded; same-process recovery - AC-3

## Executed Cycles

### Cycle 1 - cache mode failure
- RED: tests/TranslationsTest.php, fails because the failed load was cached
- GREEN: src/LaravelTrustupIoTranslations.php (fetch, fetchUnlessThrottled, degraded, setViaCache)
- REFACTOR: None

### Cycle 2 - cache mode remaining behaviors
- Tests passed immediately (covered by cycle 1), committed as characterization tests. REFACTOR: None

### Cycle 3 - disk mode failure
- RED: failure wrote the main file. GREEN: setViaDisk stores only on success. Stored empty file test passed immediately.

### Cycle 4 - listener
- RED: Octane request did not clear groups. GREEN: src/Listeners/ForgetDegradedTranslations.php, provider registration. Remaining listener tests passed immediately.

Commits: see `git log` on tdd-8611, final commit 3800bd8.

## Affected Files
- src/LaravelTrustupIoTranslations.php (modified)
- src/Listeners/ForgetDegradedTranslations.php (new)
- src/LaravelTrustupIoTranslationsLoaderServiceProvider.php (modified)
- tests/TranslationsTest.php (modified)
- tests/DegradedTranslationsTest.php (new)
- .changeset/tdd-8611.md (new)

## Internal Checks
- ./cli lint --dirty : not run: package has no ./cli, tests run via docker compose
- ./cli analyse : not run: same reason
- ./cli test --compact --strict-coverage : not run; `vendor/bin/pest` 61 passed (131 assertions); --coverage not run: no coverage driver
- ./cli rector : not run: same reason

## OpenAPI
- No API endpoints affected.

## Unaddressed Findings
- Several tests were written in a batch and passed immediately, because the first GREEN implemented the sketch core.
- Coverage of new code unmeasured (no driver).
