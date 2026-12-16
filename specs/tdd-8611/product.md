# Product Spec : Never keep a failed translations load

Ticket : TDD-8611, branch `tdd-8611`

## Problem Statement

Apps using the translations loader fetch their texts from the central translation source. When the source takes longer than 2 seconds to answer, the loader gets nothing back. It then keeps that empty result exactly as if it were a good one:

- in the app's shared store for 24 hours;
- in the local file for 24 hours, when the app uses one;
- for the whole life of a long-running worker process.

Every page served during that time shows raw keys (for example `ai.time.today`) instead of texts, even once the source answers again within milliseconds.

Observed on 2026-12-16 on the worksite staging app:

- the translation source was starting up from zero (15 to 19 seconds);
- the loader gave up after 2 seconds, at 12:01:24 and again at 12:27:07 UTC;
- the empty result was kept for 24 hours, and users saw raw keys in the AI assistant;
- a direct check afterwards answered in 0.3 seconds with all texts present.

Cause: a failed load is stored and reused like a successful one.

Cost of leaving it: any short outage or slow start of the translation source turns into up to a day of untranslated screens in every app that uses the loader, and only a manual clean-up ends it early.

## Actors

-   App user : reads the app's screens in their language
-   App : asks the loader for its texts on each page it builds

## Acceptance Criteria

### AC-1 : A failed load is never kept

-   **Who** : App
-   **Given** : the translation source does not answer, or answers with an error, within the time limit
-   **When** : the app asks for its texts
-   **Then** : the system shall keep nothing from that attempt, neither in the shared store, the local file nor the running process, so that a later request asks the source again and keeps its texts once it answers

### AC-2 : Last good texts are served during an outage

-   **Who** : App user
-   **Given** : the app received its texts successfully at least once before, and the translation source is now unavailable
-   **When** : the app builds a page
-   **Then** : the system shall show the texts from the last successful load
-   **Otherwise** : if the app never received its texts successfully, then the system shall show the keys for this page only and ask the source again on a later request

### AC-3 : A long-running process recovers without a restart

-   **Who** : App user
-   **Given** : a long-running worker process built pages while the translation source was unavailable
-   **When** : the source answers again and the process builds its next page
-   **Then** : the system shall show the translated texts on that page, without restarting the process

## Edge Cases

-   Source still unavailable on many consecutive requests : the app does not wait the full time limit for every text group of every page; it asks the source again at most once per minute and serves the last good texts in between
-   Source answers successfully with no text at all for the app : treated as a failed load, never kept
-   Successful load after a failure : kept for the usual duration, replacing the last good texts

## Out of Scope

-   The 2-second time limit itself
-   Keeping the translation source warm (handled on the hosting side)
-   Apps still on the 0.0.x line of the loader (www.trustup.pro, my.trustup.pro)
-   Updating the loader version in each consuming app (follow-up, one change per app)
