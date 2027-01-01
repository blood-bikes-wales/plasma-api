# 5NF target schema

## Summary

Target for bringing Plasma’s domain tables to fifth normal form (5NF / PJ/NF). Associations that are already 5NF-shaped stay unchanged. The work focuses on decomposing `delivery_jobs`, unifying mileage storage, and linking contents to `job_content_types` without losing historical labels.

**Implementation status:** landed. Mileage single-store (`mileage_readings.kind` = `start`\|`end`), request/leg split (`delivery_requests` + `delivery_legs`), `parties`, `milk_job_details`, and `content_type_id` + `content_label_snapshot` are in app code and migrations. API camelCase shape is unchanged.

## Scope

| In scope | Out of scope (for remaining steps) |
|----------|----------------|
| Target table predicates, keys, columns | Changing API JSON contracts |
| Mapping from current `delivery_jobs` / shift mileage | Client-visible breaking changes |
| Controlled exceptions (content snapshot, place geocode) | |

Already 5NF — keep:

- `delivery_job_service_areas` (rename conceptually to `delivery_request_service_areas`)
- `outbound_postcode_areas`, `service_areas`, `riders`, `bikes`, `users`, `job_content_types`, `blood_bike_groups`, `cancellation_reasons`
- `places` as an external geocode snapshot (not a join-dependency problem). Optional `postcode` is part of that snapshot (`database/migrations/2026_11_27_000001_add_postcode_to_places_table.php`)
- `outbound_postcode_area_audits.changes` JSON (event log, not a domain relvar)
- `audit_logs` (PLM-15): one append-only row per significant action. This is a controlled exception to 5NF. The row is written once and never updated, so it is not split into link or detail tables. Columns: `id` (uuid, the event id), `occurred_at`, `recorded_at`, `user_id`, `roles` (jsonb snapshot), `action`, `entity_type`, `entity_id` (no FK), `operation_id`, `details` (jsonb allow-list). `audit_log_purges` holds the transaction-local cutoff that lets retention delete an expired row.
- `scheduled_job_schedules`, `scheduled_job_schedule_service_areas`, `scheduled_job_schedule_jobs` (PLM-46; see §3c)
- `scheduled_job_schedule_runs`, `scheduled_job_schedule_run_requests` (PLM-47; see §3d)

## Target ERD

```mermaid
erDiagram
  parties ||--o{ delivery_requests : sender
  parties ||--o{ milk_job_details : mother
  delivery_requests ||--|{ delivery_legs : has
  delivery_requests ||--o| milk_job_details : subtype
  delivery_requests }o--o| job_content_types : catalog
  delivery_requests }o--o{ service_areas : pivot
  delivery_requests ||--o{ delivery_request_blood_bike_group_handoffs : ends
  blood_bike_groups ||--o{ delivery_request_blood_bike_group_handoffs : catalog
  delivery_legs }o--|| places : collection
  delivery_legs }o--|| places : delivery
  delivery_legs }o--o| operational_shifts : allocated
  delivery_legs }o--o| riders : planned
  operational_shifts ||--o{ mileage_readings : readings
  users ||--o{ delivery_requests : created_by
  users ||--o{ operational_shifts : logged_on_off
  users ||--o{ mileage_readings : recorded_by
```

## 1. Request vs leg split

Today one `delivery_jobs` row holds request-level facts and hop-level facts. Relay creation copies request-level columns onto each leg (`DeliveryJobService::createRelayLegs`), which yields FD `parent_job_id → shared attrs` where `parent_job_id` is not a candidate key (BCNF break).

**Rule:** every transport is a `delivery_requests` row with one or more `delivery_legs`. A non-relay job is a request with a single leg (`leg_number = 1`). Relay parents stop being a second “job” shape; the request row is the parent, legs are the only allocatable units.

### `delivery_requests`

Predicate: *one clinical/transport request*.

| Column | Type | Null | Notes |
|--------|------|------|-------|
| `id` | uuid PK | NO | |
| `reference` | varchar UK | NO | e.g. `JB-0001` (never `-Ln`) |
| `status` | varchar | NO | Overall request status (today’s parent/standalone status; still updated by `RelayJobStatusAggregator` logic) |
| `job_type` | varchar | NO | `standard` \| `milk` (default `standard`); cheap filter |
| `is_bereavement` | boolean | NO | default false |
| `sender_party_id` | uuid FK → `parties` | NO | |
| `content_type_id` | uuid FK → `job_content_types` | YES | Set when created from catalog |
| `content_label_snapshot` | text | NO | Immutable label at create (replaces `contents`) |
| `other_contents` | text | YES | Required description when the catalog name is exactly `Other`; null otherwise |
| `scheduled_collection_at` | timestamp | YES | Shared across all legs |
| `created_by_user_id` | uuid FK → `users` | NO | |
| `created_at` / `updated_at` | timestamp | YES | |

### `delivery_legs`

Predicate: *one hop of a request*.

| Column | Type | Null | Notes |
|--------|------|------|-------|
| `id` | uuid PK | NO | Public job id for allocate/collect/deliver (today’s leg or standalone job id) |
| `request_id` | uuid FK → `delivery_requests` | NO | Replaces `parent_job_id`; always set |
| `leg_number` | smallint | NO | `1…n`; unique with `request_id` |
| `reference` | varchar UK | NO | Standalone: same as request; relay: `{request.reference}-L{n}` |
| `status` | varchar | NO | Leg lifecycle only |
| `collection_place_id` | uuid FK → `places` | NO | |
| `delivery_place_id` | uuid FK → `places` | NO | |
| `collection_notes` | text | YES | |
| `delivery_notes` | text | YES | |
| `estimated_collection_at` | timestamp | YES | Hop timing (not copied from siblings) |
| `estimated_delivery_at` | timestamp | YES | |
| `planned_arrival_at` | timestamp | YES | Rendezvous arrival on relay |
| `operational_shift_id` | uuid FK → `operational_shifts` | YES | null on delete; the only Allocated binding |
| `planned_rider_id` | uuid FK → `riders` | YES | Optional directory rider on a future job; stays set after the shift is bound. Constraint `delivery_legs_planned_rider_fk` |
| `allocated_at` | timestamp | YES | |
| `contents_confirmed` | boolean | YES | |
| `receipt_number` | varchar | YES | |
| `collected_at` | timestamp | YES | |
| `recipient` | varchar | YES | |
| `no_recipient` | boolean | NO | default false |
| `delivered_at` | timestamp | YES | |
| `cancellation_reason_id` | uuid FK → `cancellation_reasons` | YES | Set on cancel; restrict on delete (retire instead) |
| `cancellation_reason_snapshot` | varchar(100) | YES | Catalog name at the moment of cancelling, so renames and retirements never change history |
| `cancellation_note` | text | YES | Optional free text; required when the reason name is exactly `Other` |
| `cancelled_at` | timestamp | YES | |
| `created_at` / `updated_at` | timestamp | YES | |

Keys / indexes:

- PK `id`
- UK `reference`
- UK `(request_id, leg_number)` (same guarantee as today’s `delivery_jobs_parent_job_id_leg_number_unique`, but always populated)

### `delivery_request_service_areas`

Same shape as today’s pivot; FK target becomes `delivery_requests.id` instead of `delivery_jobs.id`. Synced once on the request (not re-copied per leg).

### Column mapping from `delivery_jobs`

| Current `delivery_jobs` column | Target |
|--------------------------------|--------|
| `id` | `delivery_legs.id` (allocatable unit). New `delivery_requests.id` for the request header |
| `reference` | Request: base ref. Leg: base or `-Ln` |
| `status` | Both: request = aggregate/overall; leg = hop lifecycle |
| `sender_name` / `sender_phone` / `sender_organisation` | `parties` via `sender_party_id` |
| `mother_*` / `milk_millilitres` | `milk_job_details` (+ mother `parties`) |
| `job_type` / `is_bereavement` | `delivery_requests` |
| `contents` | `content_label_snapshot` (+ optional `content_type_id`) |
| `scheduled_collection_at` / `created_by_user_id` | `delivery_requests` |
| `collection_*` / `delivery_*` / estimates / `planned_arrival_at` | `delivery_legs` |
| `operational_shift_id` / `allocated_at` / collect / deliver / cancel fields | `delivery_legs` (the old free-text `cancellation_reason` becomes `cancellation_note`) |
| `parent_job_id` / `leg_number` | `request_id` / `leg_number` (always set) |

## 2. Parties and milk subtype

### `parties`

Predicate: *a named contact used on a request*.

| Column | Type | Null |
|--------|------|------|
| `id` | uuid PK | NO |
| `name` | varchar | NO |
| `phone` | varchar | NO |
| `phone_secondary` | varchar | YES |
| `organisation` | varchar | YES |
| `created_at` / `updated_at` | timestamp | YES |

No global uniqueness on phone/name (same person may be entered afresh per request). Deduping contacts is explicitly out of scope for 5NF.

### `milk_job_details`

Predicate: *milk-specific attributes of a request*.

| Column | Type | Null | Notes |
|--------|------|------|-------|
| `delivery_request_id` | uuid PK/FK → `delivery_requests` | NO | |
| `milk_millilitres` | unsigned integer | NO | |
| `mother_party_id` | uuid FK → `parties` | YES | Null when the milk job is a transfer with no mother (`2026_12_23_000001_make_mother_party_id_nullable_on_milk_job_details_table.php`). A blank mother on create is stored as no mother (`app/Support/MotherContact.php`) |
| `tag_number` | string | YES | Set at collect; one per request |

Constraints (committed):

1. Keep `delivery_requests.job_type` for filtering.
2. Enforce: `job_type = 'milk'` **iff** a `milk_job_details` row exists (DB trigger or deferred check).
3. Forbid `milk_millilitres` / mother fields on non-milk requests by absence of the subtype table (no nullable milk columns on the request row).

## 3. Contents catalog + snapshot

| Mechanism | Role |
|-----------|------|
| `job_content_types` | Editable catalog (unchanged) |
| `content_type_id` | Normalized link when the picker value is known |
| `content_label_snapshot` | Historical label; survives rename/retire |
| Reserved `Milk` name | Milk jobs must use catalog contents `Milk`; standard jobs must not (`app/Support/MilkContents.php`). Data fix: `2026_12_24_000001_move_standard_milk_transfers_to_milk_jobs.php` |

Controlled redundancy: snapshot duplicates the catalog name at create time. Pure 5NF would store only the FK; Plasma keeps the snapshot so completed jobs remain readable after catalog edits (matches current API note on `PATCH /api/job-contents/{id}`).

## 3b. Blood bike group handoffs (request ends)

Overall collect-from / deliver-to may optionally be a handover with another blood bike group. Places remain geocode destinations on legs; the handoff is a request-level fact (intermediate relay legs are irrelevant).

| Mechanism | Role |
|-----------|------|
| `blood_bike_groups` | Editable catalog |
| `delivery_request_blood_bike_group_handoffs` | Optional row per `(delivery_request_id, end)` where `end` is `collection` \| `delivery` |
| `blood_bike_group_id` | Normalized link when known |
| `name_snapshot` | Historical label; same controlled redundancy as contents |

Absence of a handoff row means that end is not a group handover (no nullable group columns on `delivery_requests`).

## 3b-ii. Cancellation reasons (PLM-59)

| Mechanism | Role |
|-----------|------|
| `cancellation_reasons` | Editable catalog (trustee/admin); starter list in `CancellationReasonSeeder` |
| `delivery_legs.cancellation_reason_id` | Normalized link, set with `cancelled_at` |
| `delivery_legs.cancellation_reason_snapshot` | Historical label; same controlled redundancy as contents |
| `delivery_legs.cancellation_note` | Optional free text; required when the reason is `Other` |

Cancellation stays on the leg beside `cancelled_at` (a relay cancel writes the same reason to every open leg), so the reason columns are null exactly when `cancelled_at` is null.

## 3c. Recurring run templates (PLM-46)

A schedule is a reusable template; it never becomes allocatable itself. PLM-47 (midnight auto-create, §3d) reads these tables to create real `delivery_requests` rows on the days the schedule runs.

### `scheduled_job_schedules`

Predicate: *one recurring-run template header*. Trustee/admin-managed only (`manage-scheduled-jobs`); never a controller capability.

| Column | Type | Null | Notes |
|--------|------|------|-------|
| `id` | uuid PK | NO | |
| `name` | varchar | NO | |
| `runs_bank_holidays` | boolean | NO | default false; combinable with weekday rows and `runs_on_date` |
| `runs_on_date` | date | YES | Optional single extra date, combinable with the flags/rows above |
| `rota_title` | varchar | YES | Three Rings rota name (or shift title, per `THREE_RINGS_SHIFT_TYPE_SOURCE`) matched at 00:01, ignoring case and extra spaces. Blank means the run is never created automatically |
| `active` | boolean | NO | default true; soft deactivate without losing history. Hard `DELETE` is also supported |
| `created_by_user_id` | uuid FK → `users` | NO | restrict on delete |
| `created_at` / `updated_at` | timestamp | YES | |

Keys: PK `id`; index `(active, name)`.

Weekday membership is **not** a boolean bundle on the header. Each chosen day is its own row in `scheduled_job_schedule_days` so a run can be Mon-only, every day, or “every day except Friday and Saturday” without packing mutually independent facts into one column. PLM-46 originally stored `runs_weekdays` / `runs_saturday` / `runs_sunday`; those flags are migrated onto day rows and dropped.

### `scheduled_job_schedule_days`

Predicate: *this schedule runs on this ISO weekday* (`1` = Monday … `7` = Sunday). Bank holidays are a different fact (`runs_bank_holidays` on the header), not a day row.

| Column | Type | Null | Notes |
|--------|------|------|-------|
| `id` | uuid PK | NO | surrogate key so every Plasma table keeps a UUID PK |
| `scheduled_job_schedule_id` | uuid FK → `scheduled_job_schedules` | NO | cascade on delete |
| `day_of_week` | unsigned tinyint | NO | ISO-8601 1–7; matches `Carbon::dayOfWeekIso` for PLM-47 |

Keys: PK `id`; unique `(scheduled_job_schedule_id, day_of_week)` matching the natural predicate.

### `scheduled_job_schedule_service_areas`

Pivot, same shape as `delivery_request_service_areas`: `(scheduled_job_schedule_id, service_area_id)` composite PK, cascade on schedule delete, restrict on service-area delete. Reuses the same `service_areas` codes already offered on job create (not a separate single-area field).

### `scheduled_job_schedule_jobs`

Predicate: *one fixed job under a template*. Same facts as a live standard/milk job, minus `scheduled_collection_at` / `planned_rider_id` (irrelevant to a template, since a template has no concrete date or shift), plus its own `pickup_time` and a `position` for ordering multiple fixed jobs under one schedule.

| Column | Type | Null | Notes |
|--------|------|------|-------|
| `id` | uuid PK | NO | |
| `schedule_id` | uuid FK → `scheduled_job_schedules` | NO | cascade on delete |
| `position` | unsigned smallint | NO | default 1; ordering within the schedule |
| `job_type` | varchar | NO | `standard` \| `milk`; default `standard` |
| `pickup_time` | time | NO | London wall-clock time of day (no date); becomes `scheduled_collection_at` on the run date |
| `sender_party_id` | uuid FK → `parties` | NO | restrict on delete |
| `mother_party_id` | uuid FK → `parties` | YES | milk jobs only |
| `milk_millilitres` | unsigned integer | YES | |
| `is_bereavement` | boolean | NO | default false |
| `collection_place_id` / `delivery_place_id` | uuid FK → `places` | NO | restrict on delete |
| `collection_notes` / `delivery_notes` | text | YES | |
| `collection_blood_bike_group_id` / `delivery_blood_bike_group_id` | uuid FK → `blood_bike_groups` | YES | restrict on delete; same optional handoff pattern as §3b |
| `content_type_id` | uuid FK → `job_content_types` | YES | null on delete |
| `content_label_snapshot` | text | NO | Same controlled redundancy as §3 |
| `other_contents` | text | YES | Required when the catalog name is exactly `Other` |
| `created_at` / `updated_at` | timestamp | YES | |

Keys: PK `id`; index `(schedule_id, position)`.

## 3d. Scheduled run outcomes (PLM-47)

At 00:01 Europe/London `php artisan scheduled-jobs:instantiate` handles every active schedule that runs on the London date. A single date (`runs_on_date`) always runs; on a bank holiday (england-and-wales list in `config/scheduled_jobs.php`) only schedules with `runs_bank_holidays` run, whatever weekday rows they have; otherwise the weekday rows decide. When exactly one volunteer is on the schedule's Three Rings rota for shifts starting that London day, every fixed job becomes a live job in one transaction, created by the system user and assigned to that rider through `delivery_legs.planned_rider_id` (bound to their shift at logon, or at once if they are already on shift). Otherwise nothing is created and the outcome is recorded for the desk (PLM-48).

### `scheduled_job_schedule_runs`

Predicate: *this schedule was handled for this London date with this outcome*. Also the idempotency lock: a second run for the same date does nothing.

| Column | Type | Null | Notes |
|--------|------|------|-------|
| `id` | uuid PK | NO | |
| `schedule_id` | uuid FK → `scheduled_job_schedules` | YES | null on delete, so history survives a deleted template |
| `schedule_name` | varchar | NO | Snapshot of the template name |
| `run_date` | date | NO | London calendar date |
| `outcome` | varchar | NO | `instantiated` \| `skipped_no_rota_title` \| `skipped_no_rider` \| `skipped_multiple_riders` \| `failed` |
| `rota_title` | varchar | YES | The matched Three Rings label as written there |
| `detail` | text | YES | Reason or error, at most 1000 characters |
| `source` | varchar | NO | `system` (nightly) \| `controller` (PLM-48) |
| `created_by_user_id` | uuid FK → `users` | NO | restrict on delete |
| `created_at` / `updated_at` | timestamp | YES | |

Keys: PK `id`; unique `(schedule_id, run_date)`; index `(run_date, outcome)`. A non-instantiated row may later become `instantiated` (`--retry` or PLM-48); `instantiated` is final; rows are never deleted.

### `scheduled_job_schedule_run_requests`

Predicate: *this live request was created by this run for template job N*. Carries the "came from a scheduled run" mark instead of a nullable column on `delivery_requests`.

| Column | Type | Null | Notes |
|--------|------|------|-------|
| `delivery_request_id` | uuid PK, FK → `delivery_requests` | NO | cascade on delete |
| `run_id` | uuid FK → `scheduled_job_schedule_runs` | NO | cascade on delete |
| `position` | unsigned smallint | NO | Template job position |

Keys: PK `delivery_request_id`; unique `(run_id, position)`.

Jobs linked here stay editable after their pickup time even with a planned rider: the run names the rider at 00:01, often after or close to the pickup.

## 3e. Collector location shares (PLM-110)

A controller issues a short-lived invitation so the person at a hard-to-find pickup can pin their location. The pin is applied to the job later by the controller, through the normal job create or edit path. These tables do not store what3words words, job ids, or the raw token.

### `location_shares`

Predicate: *a controller issued one time-limited invitation for a person at a pickup to pin their location*.

| Column | Type | Null | Notes |
|--------|------|------|-------|
| `id` | uuid PK | NO | |
| `created_by_user_id` | uuid FK → `users` | NO | restrict on delete |
| `token_hash` | char(64) | NO | unique; SHA-256 of the raw token |
| `expires_at` | timestamp | NO | indexed; 2 hours from mint |
| `revoked_at` | timestamp | YES | set when the controller cancels a pending link |
| `created_at` / `updated_at` | timestamp | YES | |

Keys: PK `id`; unique `token_hash`; index `expires_at`. Minting deletes rows whose `expires_at` is more than 24 hours in the past.

### `location_share_pins`

Predicate: *this invitation received its one confirmed pin*.

| Column | Type | Null | Notes |
|--------|------|------|-------|
| `location_share_id` | uuid PK, FK → `location_shares` | NO | cascade on delete; the primary key makes a second pin impossible |
| `latitude` | decimal(10,7) | NO | |
| `longitude` | decimal(10,7) | NO | |
| `created_at` | timestamp | NO | |

## 4. Mileage single source of truth

Today log-off writes `operational_shifts.end_mileage` and a 1:1 `mileage_readings` row with the same number. Start mileage lives only on the shift.

### Remove from `operational_shifts`

- `start_mileage`
- `end_mileage`
- `end_mileage_reason` (moves onto the end reading’s `reason`)
- Keep `mileage_variance_reason` only if it describes the logon event independently; prefer storing that text on the **start** reading’s `reason` and drop the shift column when implementing

### `mileage_readings` (revised)

Predicate: *one odometer observation for a shift*.

| Column | Type | Null | Notes |
|--------|------|------|-------|
| `id` | uuid PK | NO | |
| `operational_shift_id` | uuid FK → `operational_shifts` | NO | |
| `kind` | varchar | NO | `start` \| `end` |
| `mileage` | integer | NO | |
| `reason` | text | YES | Start: variance vs bike current; end: silly-distance explanation |
| `recorded_at` | timestamp | NO | |
| `recorded_by_user_id` | uuid FK → `users` | NO | |
| `created_at` / `updated_at` | timestamp | YES | |

Keys:

- UK `(operational_shift_id, kind)` — replaces today’s UK on `operational_shift_id` alone
- Check: `kind IN ('start', 'end')`
- Every shift has a bike and a `start` reading at logon; logoff writes the matching `end` reading

`Bike::currentMileage()` continues to read the latest `mileage_readings` row (any kind), so bike log behaviour stays intact.

## 5. API compatibility (flat JSON)

Clients (Plasma Controller) must not need to know about the split. Presenters keep today’s camelCase shapes.

### Jobs — [`DeliveryJobResource`](../../app/Http/Resources/DeliveryJobResource.php)

| JSON field | Reads from |
|------------|------------|
| `id`, `reference`, `status`, leg lifecycle blocks | `delivery_legs` (the row being shown) |
| `jobType`, `isBereavement`, `scheduledCollectionAt`, `contents` | `delivery_requests` (+ snapshot) |
| `milkMillilitres`, `mother` | `milk_job_details` + mother `parties` |
| `sender` | sender `parties` |
| `isRelay` | `request.legs_count > 1` |
| `parentJobId` | For a leg in a multi-leg request: expose request id **or** keep compatibility by exposing the first/header id the SPA already treats as parent — prefer mapping `parentJobId` → `request_id` when `legs_count > 1` and this is not a synthetic “list as request” row |
| `legNumber` | `delivery_legs.leg_number` |
| `legs` | Sibling legs when serializing the request aggregate |
| `serviceAreas` | `delivery_request_service_areas` |
| `scheduledRun` (`{ runDate, scheduleName, rotaTitle }` or null) | `scheduled_job_schedule_run_requests` → `scheduled_job_schedule_runs` |
| Places / allocation / collect / deliver / cancel | `delivery_legs` |

List endpoints (`GET /api/jobs/{scope}`) continue to return **top-level** items: one resource per request for multi-leg (with nested `legs`), and the single leg flattened as today for one-leg requests — same outward shape as current parent-vs-standalone listing.

Action routes (`allocate` / `collect` / `deliver` / `cancel`) keep taking a leg (or request) uuid; services load the leg and its request instead of one wide model.

### Shifts — [`ActiveShiftResource`](../../app/Http/Resources/ActiveShiftResource.php)

| JSON field | Reads from |
|------------|------------|
| `startMileage` | `mileage_readings` where `kind = 'start'` |
| `mileageVarianceReason` | that start reading’s `reason` (or retained shift column until dropped) |
| Other fields | `operational_shifts` unchanged |

Logon/logoff request bodies (`startMileage`, `endMileage`) stay the same; `OperationalShiftService` writes readings instead of shift mileage columns.

### Bike directory

`mileageHistory` / `lastRecordedMileage` already come from `mileage_readings`; after the change they include start and end kinds (still chronological by `recorded_at`).

## Implementation order

1. ~~Mileage `kind` + drop shift mileage columns~~
2. ~~Request / leg split + pivot retarget~~
3. ~~`parties` + `milk_job_details`~~
4. ~~`content_type_id` beside snapshot~~

## Related code

- [`app/Models/DeliveryJob.php`](../../app/Models/DeliveryJob.php)
- [`app/Services/Jobs/DeliveryJobService.php`](../../app/Services/Jobs/DeliveryJobService.php)
- [`app/Services/Shifts/OperationalShiftService.php`](../../app/Services/Shifts/OperationalShiftService.php)
- [`app/Models/MileageReading.php`](../../app/Models/MileageReading.php)
- [`app/Models/Bike.php`](../../app/Models/Bike.php) (`currentMileage`)
- [`app/Services/ScheduledJobs/ScheduledJobScheduleService.php`](../../app/Services/ScheduledJobs/ScheduledJobScheduleService.php) (PLM-46 recurring run templates)
- [`app/Services/ScheduledJobs/NightlyScheduledRunService.php`](../../app/Services/ScheduledJobs/NightlyScheduledRunService.php) and [`ScheduledRunInstantiator.php`](../../app/Services/ScheduledJobs/ScheduledRunInstantiator.php) (PLM-47 nightly auto-create)
- Migrations under `database/migrations/` for `delivery_jobs`, operational shifts, `job_content_types`, `scheduled_job_schedules`
