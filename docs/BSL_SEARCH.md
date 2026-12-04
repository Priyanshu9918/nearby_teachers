# BSL subject search

Run the new migration before using the feature. In Admin > Institutes, edit an existing institute and enable **BSL search institute**. Alternatively an authenticated API admin can PATCH `/profiles/institute/{userId}/bsl` with `{"is_bsl":true}`. These API routes have no `/api` prefix in this application's bootstrap configuration.

Only one institute can have `is_bsl=true`; a generated nullable unique slot also enforces this at database level. Disable the current institute before enabling another. Existing BSL Verified badge behavior is independent and unchanged.

Enabling BSL removes existing non-BSL subject assignments and assigns all currently BSL-marked subjects in the same transaction. Re-enabling is idempotent. Creating or updating subjects through the admin catalog adds missing BSL subjects to the selected institute. Direct database edits/imports are outside this synchronization contract. Disabling the institute retains its subject assignments.

Pass `subjectId` to `/search`, `/search/dashboard`, `/search/counts`; `/search/by-subject/{subjectId}` uses its path parameter. For BSL subjects only the designated institute is returned, independently of radius, city, country or lesson mode, except `/search/other-city`, which requires a matching city, state, or country. Suspended institutes are excluded. Free-only filtering still applies. No designated institute means empty results, with no teacher fallback. BSL subject searches do not require location or coordinates on subject-driven search endpoints, including `/search/filter`; `/search/other-city` requires a location. Supplied values are still validated; other required parameters and non-geographic filters remain in effect. Dashboard center coordinates are null when omitted. Dashboard and counts accept optional subjectId; other search endpoints retain their non-BSL behavior. BSL routing uses subjectId only; q retains ordinary provider-name search and does not resolve courses. In the BSL subject branch q does not filter the designated institute.


The institute report and its shared CSV export explicitly expose `is_bsl`. Version 1 events `institute.bsl_search_changed` (before/after flag) , `institute.bsl_subjects_removed` (removed non-BSL numeric subject IDs) and `institute.bsl_subjects_assigned` (added numeric subject IDs) are recorded in the source transaction. Browser admin actions have no application-user actor; API actions record the authenticated admin ID. No historical backfill is inferred. Existing independently editable subject assignments and direct database changes are not reconstructed by these events.

Integration checks are in SearchDashboardTest and require a disposable MySQL database supplied via ONBOARDING_TEST_DATABASE ending in `_test`.

For `/search/other-city`, city may be omitted when state or country is supplied.

`/search/other-city` accepts `city`, `state`, or `country`, optionally with `subjectId`; multiple supplied text fields must all match. The designated, non-suspended BSL institute matches the requested location field even without online availability. Ordinary providers still require online availability and matching location. Explicit non-BSL subject and name filters still apply. Results expose a boolean `is_bsl` so clients can preserve this online-availability exception.

Examples: `/search/other-city?city=Noida&subjectId=123`,
`/search/other-city?state=Uttar%20Pradesh&subjectId=123`, and
`/search/other-city?country=India&subjectId=123`. Numeric `cityId`, `stateId`,
and `countryId` remain supported for stable catalog identity. The
`/search/other-city` endpoint also accepts `city_id`, `state_id`, and
`country_id` as aliases. Conflicting snake case and camel case IDs return 422.

Provider results from `/search/other-city` and every provider-list tier of `/search/by-subject/{subjectId}` include `subjects: [{id, name, is_bsl}]` for assigned courses, or `[]` when none are assigned. Country aggregate responses retain their existing shape.

For a worldwide nearest-first list of a normal subject, call
`/search/by-subject/{subjectId}?tier=other-countries&lat=28.58&lng=77.31&page=1&perPage=50`.
The response has `results`, `totalCount`, `page`, and `perPage`. Results with GPS
coordinates sort by distance ascending; profiles without coordinates follow, with
referral points and numeric user ID breaking ties. `perPage` is capped at 50.
Without coordinates, the same endpoint returns worldwide profiles ranked by referral
points, weighted rating, then user ID, with `distance_km: null`. The `countries`
aggregate remains in the response for existing clients. `/search/other-city`
accepts optional paired `lat` and `lng` and sorts its selected location results by
distance when provided; without coordinates it retains its existing ranking.
Search analytics stores rounded coordinate bands, not exact coordinates.
`tier=nearby` also accepts no coordinates; it then returns up to 50 subject
matches ranked by referral points and weighted rating, with `distance_km: null`.
Supplying one coordinate or a radius without both coordinates returns 422.

The home dashboard also includes eligible institutes marked `is_bsl` or
`is_bsl_official` without a BSL subject filter, regardless of radius or missing
coordinates. Results rank by referral points first; BSL/official status breaks
ties. Institutes are returned once, with counts reflecting the complete list.
Missing coordinates and distance remain null. Completed
registration, verified phone, matching role and no suspension are required in
this ordinary dashboard branch. Explicit BSL subject routing remains unchanged.
This changes discovery only; no business state changes or new history events
are introduced. Existing dashboard search analytics count the final list.

`/search/by-subject/{subjectId}` excludes the designated `is_bsl` institute
from every normal-subject tier, counts and country aggregates, even if a normal
subject was independently assigned. Selecting a BSL subject retains the global
single-institute response. The dashboard is unchanged. No business mutations
or new history events are introduced; search analytics retain final result counts.
