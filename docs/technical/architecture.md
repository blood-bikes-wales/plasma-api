# Architecture

## Summary

Plasma API is a thin Laravel JSON layer in front of Google Workspace identity and Three Rings volunteer data. The Plasma Controller SPA obtains a Google ID token and calls `/api/*` with `Authorization: Bearer …`. Middleware verifies the token, enforces the Workspace domain, provisions a local `User`, then resolves Plasma roles from the cached Three Rings directory by matching the user's email. Controllers stay thin; business rules belong in services.

## Components

| Component | Responsibility | Location |
|-----------|----------------|----------|
| HTTP API | Public JSON routes under `/api` | `routes/api.php`, `bootstrap/app.php` |
| Access control | Capability matrix + admin hierarchy | `app/Authorization/`, `EnsureHasCapability` (`access`) |
| Workspace auth middleware | Verify ID token, domain, provision user | `app/Http/Middleware/AuthenticateGoogleWorkspace.php` |
| Role attachment middleware | Resolve Plasma roles from Three Rings directory | `app/Http/Middleware/AttachUserRoles.php` |
| Role resolver | Match email to volunteer; map Three Rings role names | `app/Services/Roles/UserRoleResolver.php` |
| ID token verifier | `Google\Client::verifyIdToken` | `app/Services/Auth/GoogleApiClientIdTokenVerifier.php` |
| User + audit models | Persist identity; log auth failures | `app/Models/User.php`, `app/Models/AuthAuditLog.php` |
| Three Rings client | Read-only directory and shift fetches + cache | `app/Services/ThreeRings/` |
| what3words client | Server-side proxy for convert, autosuggest, and grid-section; key never leaves the API | `app/Services/What3words/` |
| Location shares | Time-limited capability links so a collector can pin a pickup without Google login | `app/Services/LocationShares/` |
| Operational shifts | Plasma-owned logon/logoff with bike mileage | `app/Services/Shifts/` |
| Delivery jobs | Create, schedule, relay, lifecycle actions, list by scope, field corrections | `app/Services/Jobs/` |
| Catalogs | Job contents, blood bike groups, cancellation reasons | `app/Services/JobContents/`, `BloodBikeGroups/`, `CancellationReasons/` |
| Postcode areas | Outbound UK postcode → service area; lookup and import | `app/Services/PostcodeAreas/PostcodeAreaService.php` |
| Scheduled runs | Trustee templates; nightly instantiate at 00:01 Europe/London | `app/Services/ScheduledJobs/` |
| Audit trail | Queued append-only log of job, shift, and bike actions; trustee read | `app/Services/Audit/` |
| Volunteer directory | Search Three Rings volunteers (read-only) | `app/Services/Directory/VolunteerDirectoryService.php` |
| Bike log | Search bikes; detail with mileage history | `app/Services/Bikes/BikeLogService.php` |
| CORS | Allow SPA origins | `config/cors.php` |
| GCP hosting | Cloud Run, Cloud SQL, Secret Manager, WIF | `infrastructure/` |

## Data / control flow

```mermaid
flowchart LR
  Spa[PlasmaControllerSPA] -->|"Bearer ID token"| Api[LaravelApi]
  Api --> AuthMw[AuthenticateGoogleWorkspace]
  AuthMw --> Verifier[GoogleIdTokenVerifier]
  Verifier --> Google[GoogleTokenEndpoint]
  AuthMw --> Users[(users)]
  AuthMw --> RolesMw[AttachUserRoles]
  RolesMw --> Resolver[UserRoleResolver]
  Resolver --> ThreeRingsClient
  AuthMw -->|"on failure"| Audit[(auth_audit_logs)]
  Api --> Shifts[OperationalShiftService]
  Shifts --> Bikes[(bikes)]
  Shifts --> Duty[(operational_shifts)]
  Shifts --> Mileage[(mileage_readings)]
  Api --> Jobs[DeliveryJobService]
  Jobs --> Requests[(delivery_requests)]
  Jobs --> Legs[(delivery_legs)]
  Jobs --> Parties[(parties)]
  Jobs --> Milk[(milk_job_details)]
  Api --> Directory[VolunteerDirectoryService]
  Api --> BikeLog[BikeLogService]
  BikeLog --> Bikes
  Directory --> ThreeRingsClient
  Shifts -->|"volunteer lookup, never writes"| ThreeRingsClient
  ThreeRingsClient --> ThreeR[ThreeRingsAPI]
  ThreeRingsClient --> Cache[(cache)]
```

### Auth and role sequence

1. SPA sends `Authorization: Bearer <Google ID token>` to a route using `auth.google`.
2. Middleware reads `GOOGLE_CLIENT_ID` / `GOOGLE_ALLOWED_DOMAIN` from config (`config/services.php`, `config/auth.php`).
3. Verifier checks signature and `aud`; middleware requires `email_verified` and Workspace domain (`hd` + email suffix).
4. User is linked/created by `google_id` (fallback: email); `Auth::setUser(...)`.
5. `AttachUserRoles` runs on the `auth.google` group: fetches cached `GET /directory.json`, finds the volunteer whose `email` or `email_alt` matches the signed-in user, maps Three Rings role names to Plasma roles (`controller`, `rider`, `driver`, `trustee`), and adds `admin` when `users.is_admin` is true.
6. Resolved roles are attached to the request and exposed on `/api/me` as a `roles` string array. The API does not return a separate `is_admin` flag.
7. Failures in step 1–4 write `AuthAuditLog` and `storage/logs/auth.log` (`config/logging.php`); 401 for missing/invalid token, 403 for unverified or out-of-domain.
8. Three Rings outage during role resolution yields empty Three Rings-derived roles (admin still applies if set locally).

Local bypass: `AUTH_DISABLED` only when `APP_ENV` is `local` or `testing`.

## Key modules

- `app/Contracts/GoogleIdTokenVerifier.php` — verifier interface; bound in `app/Providers/AppServiceProvider.php`
- `app/Enums/AuthFailureReason.php` — audit failure reasons
- `app/Services/ThreeRings/ThreeRingsClient.php` — GET-only client (`/directory.json`, `/shift.json`); rate limit, configurable timeouts, fresh/stale cache, structured logging; never writes to Three Rings (BR-005)
- `app/Services/What3words/What3wordsClient.php` — GET proxy for `convert-to-3wa`, `convert-to-coordinates`, `autosuggest`, and `grid-section`; `convert-to-3wa` cached 3600s by coordinates and square centre; `grid-section` cached 3600s by bounding box; words→coordinates is never cached
- `app/Services/What3words/MapLocationResolver.php` — on job/schedule save, `w3w:` place IDs get server-derived words; Google place IDs store `what3words` as null
- `app/Services/ThreeRings/Data/Volunteer.php` — Parses live directory volunteer records (code-keyed properties, regional role names)
- `app/Enums/Role.php` — Maps Three Rings role names to Plasma roles (prefix match for regional riders/trustees; exact match for Controller)
- `app/Services/Shifts/OperationalShiftService.php` — logon/logoff, one active shift per rider and bike, mileage history on logoff
- `app/Services/Shifts/ShiftTypeResolver.php` — read-only Three Rings lookup of the rider's shift type at logon
- `app/Services/Jobs/DeliveryJobService.php` — create, schedule, relay, allocate/collect/deliver/cancel; list active and completed top-level jobs
- `app/Services/Jobs/RelayJobStatusAggregator.php` — derive request (relay) status from leg progress
- `app/Services/ScheduledJobs/ScheduledJobScheduleService.php` — CRUD for recurring run templates (PLM-46); trustee/admin only, never a controller capability
- `app/Console/Commands/InstantiateScheduledJobs.php` — `scheduled-jobs:instantiate {--date=} {--schedule=*} {--retry} {--dry-run}`; run at 00:01 Europe/London by Cloud Scheduler through the `plasma-api-scheduled-jobs` Cloud Run Job (PLM-47). Exits 1 if the bank holiday list does not cover the year or any run for the date is `failed`; skips are not failures
- `app/Console/Commands/DrainAuditQueue.php` — `audit:drain`; Cloud Scheduler starts `plasma-api-audit-drain` every 5 minutes. Exits 1 when the audit queue has a failed job or a job older than 15 minutes
- `app/Console/Commands/PruneAuditLogs.php` — `audit:prune {--dry-run}`; deletes `audit_logs` older than `AUDIT_RETENTION_MONTHS`
- `app/Services/ScheduledJobs/NightlyScheduledRunService.php` — matches schedules to the date (`ScheduledRunMatcher`, `BankHolidayCalendar`), reads the day's shifts once (`RotaRosterLookup`), and creates the jobs for the one rostered rider (`ScheduledRunInstantiator`) or records why not in `scheduled_job_schedule_runs`
- `app/Services/ScheduledJobs/SystemUser.php` — the `users` row automatic work is recorded against (`plasma-system@system.invalid`); it has no Google id, so it cannot sign in
- `app/Services/Directory/VolunteerDirectoryService.php` — filter cached Three Rings volunteers by name, role, area
- `app/Services/Bikes/BikeLogService.php` — search bikes by registration; load mileage history
- `app/Services/PostcodeAreas/PostcodeAreaService.php` — list/lookup/create/update/import outbound mappings; lookup cached 3600s by outward code; audits in `outbound_postcode_area_audits`
- `app/Support/MilkContents.php` / `MotherContact.php` / `OtherContents.php` — reserved `Milk` catalog name; blank mother means no mother; `Other` requires a description
- `app/Http/Controllers/Api/DirectoryController.php` — directory HTTP surface (`view-directory`)
- `app/Authorization/CapabilityMatrix.php` — which roles may use each named capability; admin is expanded in `Role::expand()`
- `database/migrations/` — `users`, `auth_audit_logs`, `audit_logs`, `audit_log_purges`, `bikes`, `operational_shifts`, `mileage_readings`, `places` (incl. optional `postcode`), `delivery_requests`, `delivery_legs`, `parties`, `milk_job_details` (`mother_party_id` nullable), catalogs, `outbound_postcode_areas`, scheduled-run tables, cache/jobs tables
- 5NF target schema (landed): [`docs/technical/5nf-target-schema.md`](5nf-target-schema.md)

## Current HTTP surface

Do not document routes that are not registered.

| Method | Path | Auth | Response |
|--------|------|------|----------|
| GET | `/up` | none | Health |
| GET | `/api/` | none | `{ "name": <app.name> }` |
| GET | `/api/me` | `auth.google` | Authenticated user JSON with `roles` array (no `is_admin` field) and `settings: { showCompletedJobs, jobListSort, jobListSortDirection, jobListLayout, fontScale }` (defaults `false` / `createdAt` / `newest` / `list` / `default` until the user saves) |
| GET | `/api/audit` | `auth.google` + trustee (`view-audit`; admin via hierarchy) | Newest-first audit trail. Query `limit` (1–100, default 50), `cursor`, `userId`, `action`, `entityType`, `entityId`, `from`, `to`. `{ data: [ { id, occurredAt, action, user, description, entity, operationId, details } ], meta: { nextCursor } }` |
| PATCH | `/api/me` | `auth.google` (any signed-in user, no role needed) | Change the caller's own settings; body may include `showCompletedJobs: boolean`, `jobListSort: "createdAt"|"updatedAt"`, `jobListSortDirection: "newest"|"oldest"`, `jobListLayout: "list"|"cards"`, and/or `fontScale: "small"|"default"|"large"|"extraLarge"` (at least one required, 422 otherwise); returns the updated profile |
| GET | `/api/shifts/active` | `auth.google` + any Plasma role | `{ "data": [ ActiveShift, … ] }` camelCase including `shiftType`, `rosterStartsAt`, `rosterEndsAt` (Three Rings snapshot from logon; not re-fetched) |
| GET | `/api/bikes` | `auth.google` + controller or trustee (`view-bikes`) | `{ "data": [ { id, registration, area, status, lastRecordedMileage, purchasedAt?, lastShiftNote, lastShiftNoteAt, keptAt, keptAtHomeByRiderId, keptAtHomeByRiderName } ] }` — active bikes for shift logon; optional `status` / `area` query filters require `manage-bikes`. `keptAt` is where the last rider left it (`home`/`lockup`/null); while it is `home`, only that rider (`keptAtHomeByRiderId`, the Three Rings id) can log on with or be assigned the bike (422 on `bikeId` otherwise) |
| POST | `/api/bikes` | `auth.google` + controller or trustee (`manage-bikes`; admin via hierarchy) | Create bike; body `{ registration, area, lastRecordedMileage, purchasedAt? }`; 201 |
| PATCH | `/api/bikes/{id}` | `auth.google` + controller or trustee (`manage-bikes`; admin via hierarchy) | Update registration, area, purchasedAt |
| POST | `/api/bikes/{id}/retire` | `auth.google` + controller or trustee (`manage-bikes`; admin via hierarchy) | Retire bike (no hard delete) |
| POST | `/api/bikes/{id}/return-to-lockup` | `auth.google` + controller or trustee (`manage-bikes`; admin via hierarchy) | Release a bike kept at home overnight so any rider in its area can use it; sets the last shift's `bike_kept_at` to `lockup`; 422 when the bike is not at home |
| GET | `/api/job-contents` | `auth.google` + controller or trustee (`view-job-contents`; admin via hierarchy) | `{ "data": [ { id, name } ] }` — active entries for the New Job contents picker; callers with `manage-job-contents` also get retired entries plus `active` and `sortOrder` |
| POST | `/api/job-contents` | `auth.google` + trustee/admin (`manage-job-contents`) | Add an entry; body `{ name, sortOrder?, active? }`; names are trimmed and unique ignoring case; 201 |
| PATCH | `/api/job-contents/{id}` | `auth.google` + trustee/admin (`manage-job-contents`) | Rename, deactivate/reactivate or reorder; body `{ name?, active?, sortOrder? }` (at least one). Jobs keep the text they were created with |
| GET | `/api/blood-bike-groups` | `auth.google` + controller or trustee (`view-blood-bike-groups`) | `{ "data": [ { id, name } ] }` — active groups for job pickers; managers also get retired entries plus `active` and `sortOrder` |
| POST | `/api/blood-bike-groups` | `auth.google` + trustee/admin (`manage-blood-bike-groups`) | Add a group; body `{ name, sortOrder?, active? }`; names trimmed and unique ignoring case; 201 |
| PATCH | `/api/blood-bike-groups/{id}` | `auth.google` + trustee/admin (`manage-blood-bike-groups`) | Rename, deactivate/reactivate or reorder; jobs keep the handoff `name_snapshot` they were created with |
| GET | `/api/cancellation-reasons` | `auth.google` + controller or trustee (`view-cancellation-reasons`) | `{ "data": [ { id, name } ] }` — active reasons for the cancel form; managers also get retired entries plus `active` and `sortOrder`. Starter list in `CancellationReasonSeeder` |
| POST | `/api/cancellation-reasons` | `auth.google` + trustee/admin (`manage-cancellation-reasons`) | Add a reason; body `{ name, sortOrder?, active? }`; names trimmed and unique ignoring case; 201 |
| PATCH | `/api/cancellation-reasons/{id}` | `auth.google` + trustee/admin (`manage-cancellation-reasons`) | Rename, deactivate/reactivate or reorder; cancelled jobs keep the `cancellation_reason_snapshot` they were cancelled with |
| GET | `/api/volunteers` | `auth.google` + controller (`view-volunteers`) | `{ "data": [ { id, name, areas } ] }` from Three Rings — rider picker at logon. `areas` is the list of service-area codes the rider covers, taken from their `Rider - <area>` roles via `service_areas.three_rings_role` (empty when the rider has no area role) |
| GET | `/api/directory/volunteers` | `auth.google` + any Plasma role (`view-directory`) | Volunteer search; query `q`, `role`, `area` (all optional; empty if all blank) |
| GET | `/api/directory/bikes` | `auth.google` + any Plasma role (`view-directory`) | Bike search by registration; query `q` (empty if blank) |
| GET | `/api/directory/bikes/{id}` | `auth.google` + any Plasma role (`view-directory`) | Bike detail with `mileageHistory` |
| POST | `/api/shifts/logon` | `auth.google` + controller (admin via hierarchy) | ActiveShift camelCase (`riderId`, `bikeId`, `bikeRegistration`, `startMileage`, …, `shiftType`, `rosterStartsAt`, `rosterEndsAt`). `bikeId` and `startMileage` are required. The bike must be in one of the rider's areas (see `areas` on `/api/volunteers`); otherwise 422 on `bikeId`. `shiftType` / roster times are looked up from the shift whose window contains logon, otherwise the nearest start within 24 hours, including one that has already ended, or `null` when none is in range, the rider is unrostered, or Three Rings is unavailable (never fails the logon) |
| POST | `/api/shifts/{shift}/logoff` | `auth.google` + controller (admin via hierarchy) | ActiveShift; body `{ endMileage, faults?, bikeKeptAt? }` (`lockup` default, or `home`) |
| GET | `/api/jobs/{scope}` | `auth.google` + any Plasma role | `{ "data": [ DeliveryJob, … ] }` for `active` (New/Allocated/Collected) or `completed` (Delivered/Cancelled). `completed` only lists jobs completed in the last 24 hours (the claimed `delivered_at` / `cancelled_at`, or the server-recorded `updated_at`; either being recent is enough) unless the caller's `settings.showCompletedJobs` is true. `active` is never filtered by date (a job scheduled for a later day is listed). Both lists are ordered by the caller's `settings.jobListSort` (`created_at` or `updated_at`, default `created_at`) in `settings.jobListSortDirection` (`newest` desc or `oldest` asc, default `newest`), then `id` in the same direction |
| GET | `/api/jobs/{id}` | `auth.google` + any Plasma role (`view-jobs`) | One `DeliveryJob` (uuid; a top-level job or a relay leg) shaped like the list items, never age-filtered; includes opaque `revision` for edit conflict checks; 404 for an unknown or malformed id |
| GET | `/api/jobs/{id}/edits` | `auth.google` + any Plasma role (`view-jobs`) | `{ "data": [ edit, … ] }` newest first; mother-contact change values redacted without `create-job` |
| POST | `/api/jobs` | `auth.google` + controller (`create-job`) | Delivery job camelCase (`reference`, `status: New`, Places `collection`/`delivery` including optional `postcode`); 201. `jobType` `standard` (default if omitted) or `milk`. Milk requires `milkMillilitres` (1–100000); `mother` is optional (hospital-to-hospital and milk-bank transfers have none); `isBereavement` only on a milk job with a mother. `contents` must be an active catalog name: milk jobs must use `Milk`; standard jobs must not. `Other` requires `otherContents`. `serviceAreas` required; each code must have an active outbound mapping. Optional `scheduledCollectionAt` (milk: must be future) and `plannedRiderId` (needs a future collection time). Map-picked locations use `placeId` `w3w:<words>`; the API re-derives and stores `what3words`. Google place IDs keep `what3words: null` |
| PATCH | `/api/jobs/{id}` | `auth.google` + controller (`create-job`) | Authorised field corrections (`revision` required; optional `jobDetails` / `collection` / `delivery` / `correctionReason`). Does not allocate, collect, deliver, cancel, or reopen. 409 on stale `revision` |
| POST | `/api/jobs/{id}/schedule` | `auth.google` + controller (`create-job`) | Set `scheduledCollectionAt` on a New or Allocated top-level job (not a relay leg). Body `{ scheduledCollectionAt }`. Milk times must be in the future. 422 otherwise |
| POST | `/api/jobs/{id}/relay` | `auth.google` + controller (`create-job`) | Convert a New job to relay; body `{ rendezvousPoints: [ Places location, … ] }` (optional `postcode` on each point); creates legs `{reference}-L{n}` |
| POST | `/api/jobs/{id}/actions/allocate` | `auth.google` + controller (`create-job`) | New or Allocated → Allocated (reallocate until collect); body `{ shiftId }` (active operational shift) |
| POST | `/api/jobs/{id}/actions/collect` | `auth.google` + controller (`create-job`) | Allocated → Collected; body `{ contentsConfirmed, receiptNumber, collectedAt?, tagNumber? }` (`tagNumber` required for milk, prohibited for standard; stored once on `milk_job_details`) |
| POST | `/api/jobs/{id}/actions/deliver` | `auth.google` + controller (`create-job`) | Collected → Delivered; body `{ recipient, noRecipient?, deliveredAt? }`; `recipient` is required unless `noRecipient` is true, in which case it is ignored and stored as null |
| POST | `/api/jobs/{id}/cancel` | `auth.google` + controller (`create-job`) | Cancel job (or relay parent + open legs); body `{ reasonId, note? }`. `reasonId` must be an active cancellation reason; `note` (max 2000) is required when the reason is `Other`. Response `cancellation` is `{ reasonId, reason, note, cancelledAt }` |
| GET | `/api/what3words/status` | `auth.google` + controller (`create-job`) | `{ "enabled": bool }` — true when `WHAT3WORDS_API_KEY` is set |
| GET | `/api/what3words/convert-to-3wa` | `auth.google` + controller (`create-job`) | Query `lat`, `lng`. Returns `{ words, square, coordinates, nearestPlace, country, language }` |
| GET | `/api/what3words/convert-to-coordinates` | `auth.google` + controller (`create-job`) | Query `words` (leading `///` allowed). Same square shape as convert-to-3wa |
| GET | `/api/what3words/autosuggest` | `auth.google` + controller (`create-job`) | Query `input` (three words) and optional `focus=lat,lng`. `{ suggestions: [{ words, nearestPlace, country, rank, distanceToFocusKm }] }`; clipped to GB |
| GET | `/api/what3words/grid-section` | `auth.google` + controller (`create-job`) | Query `south`, `west`, `north`, `east` (north > south, east > west). `{ "lines": [ { start: { lat, lng }, end: { lat, lng } }, … ] }` for drawing the map grid |
| POST | `/api/location-shares` | `auth.google` + controller (`create-job`) | Mint a 2-hour collector link. 201 `{ id, token, expiresAt }`. The raw token is returned once |
| GET | `/api/location-shares/{id}` | `auth.google` + controller (`create-job`) | `{ id, status, expiresAt, pin }` where `status` is `pending`, `submitted`, `expired`, or `revoked` and `pin` is null or `{ latitude, longitude, submittedAt }` |
| DELETE | `/api/location-shares/{id}` | `auth.google` + controller (`create-job`) | Revoke a pending link. 204. A submitted pin stays readable |
| GET | `/api/public/location-share` | none (header `X-Location-Share-Token`) | `{ expiresAt }` when the link is still usable. Unusable links are always 404, never 401 |
| POST | `/api/public/location-share/pin` | none (header `X-Location-Share-Token`) | Body `{ latitude, longitude }`. Stores the one pin and consumes the link. 204. Outside the UK is 422 and the link stays usable |
| GET | `/api/service-areas` | `auth.google` + controller or trustee (`view-postcode-areas`) | `{ "data": [ { code, name } ] }` — service areas that have at least one active outbound postcode mapping |
| GET | `/api/postcode-areas` | `auth.google` + controller or trustee (`view-postcode-areas`) | `{ "data": [ { id, outboundPostcode, areaCode, areaFullName, sortOrder, active, updatedAt } ] }`. Optional `q`. `includeInactive=true` only if the caller also has `manage-postcode-areas` |
| GET | `/api/postcode-areas/lookup` | `auth.google` + controller or trustee (`view-postcode-areas`) | Query `postcode` (outward or full UK). `{ "data": { outboundPostcode, areaCode, areaFullName } }` or `{ "data": null }` when unknown/inactive |
| POST | `/api/postcode-areas` | `auth.google` + trustee/admin (`manage-postcode-areas`) | Create a mapping; body `{ outboundPostcode, areaCode, areaFullName, sortOrder?, active? }`; 201 |
| PATCH | `/api/postcode-areas/{outbound_postcode_area}` | `auth.google` + trustee/admin (`manage-postcode-areas`) | Update mapping fields; deactivate with `active: false` |
| POST | `/api/postcode-areas/import` | `auth.google` + trustee/admin (`manage-postcode-areas`) | Multipart `file` (CSV or TSV, max 2048 KB). Returns `{ created, updated }` |
| GET | `/api/jobs/recurring` | `auth.google` + trustee/admin (`manage-scheduled-jobs`) | `{ "data": [ ScheduledJobSchedule, … ] }` — recurring run templates (PLM-46); never a controller capability |
| POST | `/api/jobs/recurring` | `auth.google` + trustee/admin (`manage-scheduled-jobs`) | Create a template; body `{ name, runsDays: [monday…sunday, …], runsBankHolidays?, runsOnDate?, rotaTitle?, serviceAreas: [code, …], jobs: [ ScheduledJobScheduleJob, … ] }` → resource `recurrence: { days, bankHolidays, onDate }`; 201 |
| GET | `/api/jobs/recurring/{schedule}` | `auth.google` + trustee/admin (`manage-scheduled-jobs`) | One `ScheduledJobSchedule` with `jobs` and `serviceAreas` loaded; `whereUuid` so a malformed id is a 404 |
| PATCH | `/api/jobs/recurring/{schedule}` | `auth.google` + trustee/admin (`manage-scheduled-jobs`) | Update name/recurrence/rotaTitle/serviceAreas/jobs, or flip `active` (soft deactivate/reactivate) |
| DELETE | `/api/jobs/recurring/{schedule}` | `auth.google` + trustee/admin (`manage-scheduled-jobs`) | Hard delete the template |

## Persistence and caching

| Store | Use |
|-------|-----|
| PostgreSQL 17 (Sail / Cloud SQL) | Users, settings, auth audit logs, audit logs, bikes, operational shifts, mileage readings, places, parties, delivery requests/legs, milk details, catalogs, outbound postcode areas + audits, scheduled-run tables, jobs/cache tables |
| SQLite `:memory:` | PHPUnit |
| Cache store (`database`) | Three Rings fresh/stale TTLs; what3words convert-to-3wa and grid-section (3600s); postcode lookup (3600s); shared across Cloud Run instances |

`config/scheduled_jobs.php` holds the scheduled-run timezone, the system user, and the england-and-wales bank holidays (from gov.uk, 2026–2029). A year with no entries fails closed: the nightly command records nothing and exits 1, so extend the list before it runs out.

Three Rings cache lifetimes (seconds) live under `config/services.php` → `three_rings.cache` (volunteers/directory, shifts). HTTP timeouts: `THREE_RINGS_TIMEOUT_SECONDS` (default 30), `THREE_RINGS_CONNECT_TIMEOUT_SECONDS` (default 5). Shift type shown on a logged-on rider: `THREE_RINGS_SHIFT_TYPE_SOURCE` = `rota` (default, the shift's rota name) or `title` (the shift title); the logon lookup uses a 5s timeout and a single attempt. Rate budget: 15 attempts / 60s fixed window (comments explain BR-005 GET-only and BR-008 stale fallback).

## Integrations

| System | Direction | Purpose |
|--------|-----------|---------|
| Plasma Controller SPA | Inbound (CORS + Bearer token) | UI; origins from `FRONTEND_URL` |
| Google OAuth / Workspace | Inbound token verification | Sign-in identity (`GOOGLE_CLIENT_ID`, `GOOGLE_ALLOWED_DOMAIN`) |
| Three Rings (`3r.org.uk`) | Outbound GET | Volunteer directory (`directory.json`) and shifts — read-only; roles taken from each volunteer record, not a separate admin API |
| what3words (`api.what3words.com`) | Outbound GET | Convert coordinates/words, autosuggest, and map grid for job locations (`WHAT3WORDS_API_KEY`) |
| GCP Secret Manager | Config storage | `APP_KEY`, DB password, OAuth client ID, Three Rings API key, optional what3words API key |

## Failure modes

- Invalid or missing Bearer token → 401; audit + `auth` log channel
- Unverified email or wrong Workspace domain → 403
- Signed-in user with no Plasma roles → 200 on `/api/me`, 403 on every other protected route
- Logon/logoff, bikes, volunteers, job writes, or relay without controller (or admin) → 403
- Directory routes without any Plasma role → 403
- Directory volunteer search with all query params blank → empty result (not an error)
- Directory bike search with blank `q` → empty result
- Volunteer directory when Three Rings is unavailable → 503
- Job action on wrong status (e.g. collect when New) → 422 with allowed actions
- Lifecycle actions on a relay parent (not a leg) → 422 — manage legs individually
- Relay conversion when job is not New, already relay, or is a leg → 422
- Allocate with inactive or unknown shift → 422
- Client `X-Active-Role` (and similar) headers are ignored; roles come only from Three Rings directory lookup plus local `users.is_admin` (surfaced as the `admin` role)
- Duplicate active shift (same rider or bike), unknown rider, or mileage variance without a reason → 422 with field errors
- Job locations missing place ID, coordinates, or address → 422 with field errors
- Job `serviceAreas` with a code that has no active outbound mapping → 422
- Standard job with contents `Milk`, or milk job with any other contents → 422
- Milk `scheduledCollectionAt` not in the future → 422
- Map-picked location (`w3w:`) when what3words cannot confirm the words → 422 on `placeId`; nothing is stored
- what3words proxy (including `grid-section`): missing key → 503 `what3words_not_configured`; upstream 402 → 402 `what3words_plan_required`; upstream 401/403 → 502 `what3words_key_rejected` (never 401, which would sign the SPA out); 429 → 429; timeout/5xx → 503
- Postcode lookup with a missing `postcode` query → 422; unparseable or unmapped postcode → `{ "data": null }`
- Allocate remains allowed on an Allocated job so the rider can be changed until collect
- what3words lookups are limited to 120 requests per user per minute (`what3words_rate_limited`)
- Unusable location share link (missing, unknown, expired, used, or revoked token) is always 404 `location_share_unavailable`, never 401
- Public location-share requests are limited to 60 per minute keyed on the token header
- Unknown job list scope (not `active` or `completed`) → 404
- Three Rings directory unavailable at logon (and no cache) → 503
- Three Rings rate limit or outage → client prefers fresh cache, else stale (BR-008); no write-back to Three Rings
- Terraform apply without Console OAuth client → you must supply `google_client_id`; TF cannot create the client
- Cloud Run scale-out races if you migrate on HTTP boot; use the `plasma-api-migrate` job instead
- Nightly scheduled run: Three Rings shifts unavailable → every schedule with a rota name is recorded `failed` and the command exits 1; a rostered volunteer missing from the directory, a retired blood bike group or any other error fails that schedule only, rolling back all of its jobs; no rider or more than one rider → recorded as skipped and left for the desk. Nothing retries automatically; re-run with `--retry` for the date
- Audit write failure after the change commits does not fail the request; the queued listener retries, and `audit:drain` exits 1 when the audit queue is stuck or has failed jobs
- `GET /api/audit` without trustee or admin → 403; invalid filters or cursor → 422
- `audit:prune` refuses a retention value that is blank, not a whole number, or below 1, and deletes nothing

## Conventions

From [README.md](../README.md): thin controllers; rules in services; write endpoints validate server-side with structured field errors (when writes exist).
