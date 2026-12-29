# User VO - VereinOnline User Authentication for Nextcloud

A Nextcloud authentication plugin that authenticates users against the [VereinOnline](https://vereinonline.org/) API.

## Overview

This plugin enables Nextcloud to authenticate users using their VereinOnline credentials. Passwords are never stored locally - all authentication happens against the remote VereinOnline API server.

**Key Features:**
- External authentication via VereinOnline API
- Automatic user data synchronization (display name, email, profile photo)
- Configurable nightly background sync
- Admin interface for configuration, user management, and sync control
- Support for both `config.php` and admin UI configuration
- See `appinfo/info.xml` for the supported Nextcloud version range

## Architecture

### Components

```
lib/
├── AppInfo/Application.php      # App bootstrap, backend registration
├── UserVOAuth.php               # Main authentication backend
├── Base.php                     # Base class for user backend
├── Controller/                  # HTTP/API layer
│   ├── AdminController.php      # Admin UI entry point
│   ├── ConfigController.php     # Configuration management
│   ├── UserSyncController.php   # User synchronization
│   ├── UserAccountController.php   # Duplicate management
│   ├── UserProvisioningController.php # Pre-provisioning
│   ├── GroupController.php      # Group CRUD operations
│   └── GroupSyncController.php  # Group synchronization
├── Service/                     # Business logic layer
│   ├── ApiClient.php            # VO API communication
│   ├── ConfigService.php        # Configuration management
│   ├── UserSyncService.php      # User sync logic
│   ├── UserAccountService.php   # User account operations
│   ├── UserProvisioningService.php  # Pre-provisioning logic
│   ├── GroupManagementService.php   # Group CRUD operations
│   ├── GroupSyncService.php     # Group sync logic
│   └── GroupNameHarmonizer.php  # Group name normalization
├── Settings/
│   ├── UserVOAdminSettings.php  # Admin UI template
│   └── UserVOAdminSection.php   # Admin section registration
├── Cron/
│   └── SyncUsersJob.php         # Background job for nightly sync
└── Migration/
    └── Version100XDate...php    # Database schema migrations
```

**Architecture Pattern:** Backend → Service ← Controller
- **Controllers:** Thin HTTP/routing layer, delegate to services
- **Services:** All business logic, injected dependencies
- **Backend:** Authentication, login hooks, delegates to services

### Authentication & Sync Flow

1. User enters credentials at Nextcloud login
2. `UserVOAuth::checkCanonicalPassword()` is called
3. API request sent to VereinOnline with credentials
4. On success:
   - User record created/updated in `user_vo` table
   - User data fetched from VO API (`GetMember` endpoint)
   - Display name, email, and optionally photo synced from VO
   - User metadata updated (VO user ID, last sync timestamp)
5. User logged into Nextcloud with fresh data from VO

### Configuration Precedence

The plugin supports two configuration methods with clear precedence:

1. **config.php** (highest priority) - Traditional server configuration
2. **Admin UI** (fallback) - Database-stored configuration via admin interface

`ConfigService` handles loading configuration with proper precedence.

## Installation & Configuration

### Installation

1. Place plugin in Nextcloud's `apps` directory
2. Enable via OCC: `php occ app:enable user_vo`
3. Configure via admin interface or config.php

### Configuration via config.php

Add to your Nextcloud `config/config.php`:

```php
'user_backends' => array(
    array(
        'class' => '\\OCA\\UserVO\\UserVOAuth',
        'arguments' => array(
            'https://vereinonline.org/YOUR_ORGANIZATION', // API URL
            'API_USERNAME',                                // API username
            'API_PASSWORD',                                // API password
        ),
    ),
),
```

**Note:** When configured via `config.php`, the backend is NOT auto-registered by the Application class to avoid conflicts. Nextcloud's core loads backends from this array.

### Configuration via Admin Interface

Navigate to **Settings** → **Administration** → **User VO** to:

**API Configuration:**
- Set API URL, username, and password
- Test connection to VereinOnline API
- View active configuration source

**User Data Synchronization:**
- Configure sync options (email, profile photos)
- Enable/disable nightly automatic sync
- View sync status (last run, success/failed, summary)
- Manually trigger sync for all users
- Preview local users and VO data

**User Account Management:**
- Manage duplicate users (from case-sensitivity bug)
- Scan for and manage user accounts

The admin interface shows which configuration is active and provides comprehensive sync control.

## Database Schema

The plugin uses table `oc_user_vo` (prefix may vary):

```sql
CREATE TABLE oc_user_vo (
    uid VARCHAR(64) PRIMARY KEY,
    displayname VARCHAR(64),
    backend VARCHAR(64),
    vo_user_id VARCHAR(64),           -- VereinOnline user ID
    vo_username VARCHAR(64),          -- Exact VO username (for case-insensitive matching)
    vo_group_ids TEXT,                -- Cached group memberships (JSON)
    last_synced DATETIME,             -- Last sync timestamp
    INDEX idx_vo_user_id (vo_user_id)
);
```

**Column purposes:**
- `uid`, `displayname`, `backend`: Core user identification (legacy)
- `vo_user_id`: Links to VereinOnline user ID for API calls
- `vo_username`: Stores exact VO username for case-insensitive comparison
- `vo_group_ids`: Cached group memberships for future group sync feature
- `last_synced`: Tracks when user data was last synchronized

**Important:** If you modify `user_backends` configuration, update the `backend` field to match, or users will lose their display names.

## Development

### Testing

The plugin includes a multi-layer testing strategy:

**Layer 1: Smoke Tests (Bash)**
```bash
# Run all smoke tests (~10 seconds)
./tests/smoke/test_api.sh

# Run with verbose output
./tests/smoke/test_api.sh --verbose

# Test single endpoint
./tests/smoke/test_api.sh --endpoint /admin/config-status
```

**What gets tested:**
- Critical read-only (GET) endpoints
- Config endpoints: status
- User sync: preview local/VO users, nightly sync status
- User account: scan duplicates
- Usage statistics: current numbers
- Group endpoints: fetch all/managed groups
- Not `test-config` (POST): correctly requires CSRF protection (it makes the server POST
  to an attacker-controllable URL if unprotected), and this script's plain
  `OCS-APIRequest: true` + Basic Auth doesn't reliably bypass NC's CSRF check for POST on
  NC28/29. Covered instead by `ConfigControllerTest`'s integration tests.

**What's skipped:**
- Destructive operations (save/clear config, create/delete users/groups)
- Sync operations (would modify data)
- Slow endpoints (search takes ~8s - available as commented example)

**Use cases:**
- Quick regression check before/after refactoring
- Verify API endpoints are accessible
- Validate basic response structure
- Pre-commit sanity check

**Layer 2: Unit Tests (PHPUnit)**
```bash
# Run all unit tests
./tests/run-unit-tests.sh

# Run specific test
./tests/run-unit-tests.sh Service/ConfigServiceTest.php
```

**Current coverage:**
- `ConfigService`: Configuration loading precedence, password masking
- `GroupNameHarmonizer`: Name truncation, Unicode handling, fallbacks
- `UserSyncService`: Validation logic, input sanitization
- `UserVOAuth`: `fetchUserDataFromVO()` parsing, `fetchMembersMapForUsers()` fuzzy matching
- `ApiClient`: token creation, connection-failure handling, `makeRequestWithRetry()` retry rules and time budget, token/payload hidden from stack traces
- `ClientClassifier`: app, system and browser from the names real clients send, old versions included
- `SyncUsersJob`: enable/disable flag logic, sync ordering rules
- `GroupSyncSweepJob`: no-op-when-nothing-dirty contract, kill switch, batch cap, single-backend-per-run reuse
- Additional service unit tests as needed

**What gets tested:**
- Service layer business logic with mocked dependencies
- Pure functions and data transformations
- Edge cases and error conditions
- No external dependencies (database, filesystem, network)

**Use cases:**
- Fast feedback during development (~60ms for all tests)
- Test-driven development workflow
- Ensure logic correctness before integration
- Document expected behavior

**Layer 3: Integration Tests (PHPUnit + Nextcloud)**
```bash
# Run all integration tests
./tests/run-integration-tests.sh

# Run specific test
./tests/run-integration-tests.sh Service/GroupManagementServiceTest.php
```

**Current coverage:**
- `ConfigController`: Configuration save/clear/test
- `UserAccountController`: Duplicate scanning, expose/hide users
- `UserProvisioningController`: Account creation, bulk provisioning
- `GroupController`: Group CRUD operations
- `GroupSyncController`: Group member synchronization
- `UserSyncController`: User data synchronization
- All controllers have comprehensive integration test coverage
- `Base`/`UserVOAuth`: login flow (`checkCanonicalPassword()`), case-insensitive matching, duplicate-marker safety net, `hasBackendConflict()` and the login-time conflict guard (a VO login for a uid a different backend already owns must fail, not silently create ambiguous identity)
- `UserProvisioningService`, `UserSyncService`, `UserAccountService`: real-DB coverage of search, sync, and duplicate-scan logic, incl. `backend_conflict` reporting in `searchVOUsers()` and the backend-aware error in `createAccountFromVO()`
- `GroupDeletedListener`: managed-group cleanup on NC group deletion
- `GroupSyncLedgerService`: dirty/clean sequence ledger mechanics, stale-lease redirty (the fencing-token analogue for the clean-advance)
- `GroupSyncService`/`UserVOAuth`: the B1 interleaving scenarios (concurrent write during sync, lease-expired-mid-body, throw-before/after-mutation) and the writer-side symmetric-diff dirty-marking
- `GroupSyncSweepJob`/`ForceInitialGroupSweep`: end-to-end repair of a dirty group through the real lease/sync machinery, upgrade backfill idempotency
- `LoginBackoffStore`: the `user_vo_login_backoff` table used without a memcache (expiry, cleanup, atomic `add()`, owner-checked release)
- `AuditLogService`/`AuditLogCleanupJob`: log/query/text-rendering behavior and retention-day cleanup (default + configured + non-positive-falls-back-to-default)
- `UsageStatsService`/`DailyStatsJob`/`UsageStatsController`: counting per member, one snapshot per day, CSV, the on/off setting

**What gets tested:**
- Real database operations (not mocked)
- Nextcloud services integration (IGroupManager, etc.)
- End-to-end service workflows
- External APIs still mocked (VereinOnline)

**Use cases:**
- Verify database schema works correctly
- Test service integration with Nextcloud
- Catch SQL errors and type mismatches
- Comprehensive workflow testing (~100ms per test)

**Important:** Integration tests require `@group DB` annotation to access the database.

See `tests/README.md` for detailed testing documentation and examples.

**Layer 4: Static Analysis (Psalm)**
```bash
composer install
vendor/bin/psalm --no-cache
```

Config: `psalm.xml` (errorLevel 3, targets PHP 8.0 - this app's min supported PHP). Uses the
official `nextcloud/ocp` stub package for `OCP\*` types. Pre-existing findings that are stub-
package gaps rather than real bugs (`\OC`, `Doctrine\DBAL\*`, the legacy `\OC_User_Backend` base
class - none of these are covered by the OCP-only stub package) are recorded in
`tests/psalm-baseline.xml`. Runs once against a single `nextcloud/ocp` version in CI, not a full
NC-version matrix - a deliberate simplicity/cost tradeoff for this app's size, not an oversight.

**Layer 5: JS Tests (Jest)**
```bash
cd js
npm install
npm test
```

Covers the functions in `js/admin.js` that don't depend on closure-captured DOM state:
`renderExposeCheckbox`, `renderGroups`, `renderCreationDate`, `generateSyncSummaryHTML`,
`generatePhotoErrorsHTML`, `renderGroupStatusBadge`, `renderGroupActions`,
`addPlaceholdersForMissingParents`, `sortGroupsHierarchically`, `renderAuditLogEntry`,
`renderUsageStats`, `renderClientNames`, plus
`escapeHtml`/`formatDateTime`. Most of `admin.js` is still nested inside a single `DOMContentLoaded` closure
and isn't reachable for unit testing - only functions with no closure-captured state get hoisted
to module scope for this. `js/tests/setup.js` stubs the Nextcloud-provided `t()` and `moment`
globals these functions rely on.

Closure-bound interactive behavior (button clicks, keydown listeners) is covered separately in
`js/tests/admin.interactions.test.js`, which loads the real `admin.js` into a fully isolated
per-test JSDOM instance (via `js/tests/domFixture.js`) and drives real DOM events. See that file's
header comment for a documented, narrow Jest+jsdom harness quirk it works around (not an
application bug - verified independently multiple ways).

**Layer 6: Live VO API Contract Tests**
```bash
# Fill in .env.vo-test first (see that file - gitignored, never commit it)
./tests/run-live-api-tests.sh
```

Runs against the **real** VereinOnline API using a dedicated test API account + test member
account + test group - there's no isolated VO sandbox org, so this is real production
infrastructure, just with synthetic accounts that don't touch real member data. Scope is
deliberately read-only: `VerifyLogin` with known-good credentials (called at most once per run,
cached - see `VoApiContractTest::resolveTestMemberId()`), `GetMember`, `GetMembers`, and groups
listing. Deliberately not testing a wrong-password path (real VO lockout risk). Skipped (not
failed) automatically when the `VO_TEST_*` environment variables aren't set, so it's safe to be
absent from regular dev machines. CI runs this via `.github/workflows/live-api-tests.yml` on
`workflow_dispatch` + a nightly schedule only - never on push/PR, to avoid hitting production VO
on every commit. Credentials are stored as GitHub Actions secrets, uploaded via
`scripts/upload-vo-test-secrets.sh` (reads `.env.vo-test`, pipes each value to `gh secret set` via
stdin - never as a CLI arg or in shell history).

### Creating a Release

Follow these steps to create a new release (see `readme-dev.md` for details):

1. **Update version** in `appinfo/info.xml` (e.g., to `0.3.0`)
2. **Update CHANGELOG.md** with the new version, date, and changes. Add the diff link at the bottom.
3. **Commit all changes**: `git add . && git commit -m "Release v0.3.0"`
4. **Build appstore package**: `make appstore`
5. **Verify archive contents**: `tar -tzf build/artifacts/appstore/user_vo.tar.gz`
   - Check for accidental temp/config files that shouldn't be included
6. **Test the package locally** (`<version>` = whichever nextcloud-docker-dev container you
   currently test against, e.g. `stable33`):
   - Comment out apps-extra volume mount in `docker-compose.yml`
   - Recreate container: `docker compose up -d --force-recreate <version>`
   - Copy and extract: `cp build/artifacts/appstore/user_vo.tar.gz data/shared/`
   - Install: `docker compose exec <version> tar -xzf /shared/user_vo.tar.gz -C /var/www/html/apps/ && docker compose exec <version> occ app:enable user_vo`
   - Test functionality, then clean up and restore volume mount
7. **Push to remote**: `git push origin main`
8. **Authenticate with GitHub** (if needed): `gh auth login`
9. **Create GitHub release**: `gh release create v0.3.0`
10. **Upload package**: `gh release upload v0.3.0 build/artifacts/appstore/user_vo.tar.gz`
11. **Create signature**: `openssl dgst -sha512 -sign ~/.nextcloud/certificates/user_vo.key build/artifacts/appstore/user_vo.tar.gz | openssl base64`
12. **Submit to Nextcloud appstore**: https://apps.nextcloud.com/developer/apps/releases/new
    - Use the signature and GitHub release asset link

### Building Release Packages

```bash
# Build appstore package
make appstore

# Output: build/artifacts/appstore/user_vo.tar.gz
```

The Makefile excludes development files (tests, Makefile, readme-dev.md, etc.) from the appstore package.

### ⚠️ Security: .gitignore and Makefile Exclusions

**IMPORTANT:** Whenever you add a file to `.gitignore`, also ensure it's excluded from the package in the `Makefile`.

This is **critical for PHP files** that might contain credentials (config files, test files, etc.):

1. **Add to `.gitignore`:**
   ```
   test_vo_api.php
   config_*.php
   ```

2. **Add to `Makefile` exclusions:**
   ```makefile
   --exclude="../$(app_name)/test_vo_api.php" \
   --exclude="../$(app_name)/config_*.php" \
   ```

**Why this matters:**
- `.gitignore` prevents accidental commits to version control
- Makefile exclusions prevent credentials from being packaged in releases
- Both layers of protection are necessary

**Files to watch for:**
- `test_*.php` - Test scripts with API credentials
- `config_*.php` - Configuration files with passwords
- `temp_*.php` - Temporary files that might contain sensitive data

### Commit Message Guidelines

**Before committing:**
- Always run automated tests (unit, integration, smoke)
- Always test changes manually in the UI
- Verify all functionality works as expected

**Commit message style:**
- Keep messages concise - describe what changed, not how you got there
- Use neutral, factual tone
- Avoid references to local paths, file locations, or irrelevant background info
- Focus on the actual change and its purpose

### Key Files for Development

- `appinfo/info.xml` - App metadata, version, dependencies
- `CHANGELOG.md` - Version history
- `Makefile` - Build and packaging scripts
- `readme-dev.md` - Release process documentation

### Code Structure Notes

**UserVOAuth.php:**
- Extends `Base.php` which implements Nextcloud's user backend interface
- Constructor accepts optional arguments for backward compatibility
- Falls back to `ConfigService` when no arguments provided
- `checkCanonicalPassword()` performs actual authentication via API (see "Login outcomes" below)
- `makeRequest()` handles HTTP communication with VereinOnline API
- `fetchMembersMapForUsers()` implements fuzzy name matching for auto-populate:
  - Extracts name parts from "Lastname, Firstname" format
  - Scores each member based on substring/Levenshtein distance matches
  - Prioritizes likely candidates and checks them first
  - Stops early once all target users are found

**Service Layer Architecture:**
- `ApiClient`: Centralized VO API communication
- `UserSyncService`: User data synchronization logic
- `GroupSyncService`: Group member synchronization logic
- `UserAccountService`: User account operations (duplicates, metadata)
- `UserProvisioningService`: Pre-provisioning logic (search, create accounts)
- `GroupManagementService`: Group CRUD operations
- `ConfigService`: Configuration management with precedence handling
- `LoginBackoffStore`: Short-lived login limits during VO outages (memcache or database table)
- `UsageStatsService` / `ClientClassifier`: Usage statistics (see below)
- `GroupNameHarmonizer`: Group name normalization and special character handling

**Controller Architecture:**
- Multiple focused controllers organized by feature area
- AdminController serves as UI entry point
- Each controller delegates to corresponding service (thin HTTP wrappers)
- Clean separation: HTTP concerns in controllers, business logic in services

**SyncUsersJob.php:**
- Background job for nightly user and group synchronization
- Injects `UserSyncService` and `GroupSyncService` directly
- Proper separation: cron job → service (no HTTP layer)
- Stores execution metadata in app config for admin UI display

**Case Sensitivity Fix (v0.2.0):**
- Usernames now normalized to lowercase on creation
- Existing users with mixed-case usernames remain functional
- Admin UI provides duplicate management tools

## User Data Synchronization

### Sync Behavior

**VereinOnline is the source of truth** - all user data is automatically synchronized:

- **On every login**: User data is fetched from VO and updated in Nextcloud
- **Nightly sync** (optional): Background job runs every 24 hours when enabled
- **Manual sync**: Admins can trigger immediate sync for all users

**What gets synced:**
- ✅ Display name (firstname + lastname) - always enabled
- ✅ Email address - configurable (enabled by default)
- ✅ Profile photo - configurable (enabled by default)

**Important:** Manual changes to user data in Nextcloud will be overwritten on next sync.

### Upgrade from v0.2.2 to v0.3.0

When upgrading to v0.3.0, the first sync automatically populates VO user IDs for existing users:

1. **Database migration** adds new columns (vo_user_id, vo_username, vo_group_ids, last_synced)
2. **First sync** (manual or nightly) auto-populates missing vo_user_ids:
   - Calls VereinOnline GetMembers API to get all members
   - Uses fuzzy name matching to prioritize likely candidates
   - Matches NC usernames to VO userlogin fields
   - Typically finds all users in 3-4 API calls (instead of 100+)
3. **Subsequent syncs** use populated vo_user_ids normally

**No user action required** - users don't need to log in again after upgrade.

### Nightly Sync Configuration

Background job settings (in admin interface):
- **Enabled by default** for both user and group sync - can be disabled per-install. Existing
  installs that never explicitly saved a nightly-sync setting are backfilled to enabled on
  upgrade (`ApplyUpdatedSyncDefaults` repair step); an install that ever explicitly saved a value,
  true or false, keeps it unchanged.
- **Interval**: Runs every 24 hours
- **Execution tracking**: Stores last run time, status, error messages, sync summary
- **Admin visibility**: Shows Last run → Status → Summary with color-coded badges

**Division of labor with the group sync sweep (below):** `enable_nightly_group_sync` only gates
an *unconditional* full resync of every managed group. It does NOT gate whether real, incremental
membership changes propagate: any write to `vo_group_ids` (login or nightly user sync) marks
exactly the groups that actually changed dirty via the symmetric-diff logic in
`UserVOAuth::updateVOMetadata()`, and `GroupSyncSweepJob` resyncs those regardless of this flag -
intentional, since that's propagating a change VO itself already reported, not the periodic blind
check this toggle controls.

What the toggle is still needed for: coverage from the ledger + login-triggered sync is inherently
partial, not a superset of what nightly group sync does. The ledger only sees a group whose
membership actually changed for *someone*; login-triggered sync only touches groups the
currently-logging-in user belongs to. A group with no active members, or whose membership simply
hasn't changed even though its members log in constantly, is invisible to both - its metadata
(display name, VO hierarchy/position) and membership would drift indefinitely without this
periodic, unconditional resync of every managed group. Group sync fetches each group's membership
directly from VO and no longer depends on user sync having refreshed `vo_group_ids` first, so
enabling only the group toggle is meaningful on its own now - but user sync still needs to run
too, for the (unrelated) reasons covered elsewhere: display name/email/photo sync, and keeping
`vo_group_ids` fresh for the ledger's own dirty-marking trigger.

### Background Job Management

The nightly sync is implemented as a Nextcloud background job (`lib/Cron/SyncUsersJob.php`). It:
- Checks if sync is enabled before running
- Calls `AdminController::syncFromVO()` to reuse manual sync logic
- Ensures consistency between manual and automatic syncs
- Stores execution tracking in app config (no additional database tables)
- Handles errors gracefully and logs detailed information

### Group Membership Sync: direct VO fetch, not a cached-column scan

Group membership sync (`GroupSyncService::syncSingleGroupFullLocked()`) determines a managed
group's expected members by calling VereinOnline directly per group -
`GetMembers(filter: "gruppe=<vo_group_id>")` (`UserVOAuth::fetchGroupMembers()`) - VO's own ground
truth, resolved to NC uids via the indexed `vo_user_id` column. It does **not** read the per-user
cached `vo_group_ids` column for this (that column is still written on login/user-sync and still
drives the ledger's dirty-marking below, just no longer trusted as the *membership* source).
Group correctness therefore no longer depends on any individual user's sync recency.

**Two failure signals, deliberately not conflated:**
- `VoApiUnavailableException` - a transport/HTTP-level failure (VO plausibly unreachable). The
  only signal a batch sync's circuit breaker (`ConsecutiveFailureBreaker`, shared by the sweep
  job, `syncAllManagedGroups()`, bulk group creation, and the two blocking `syncGroupsByIds()`
  callers) counts toward stopping early - 2 consecutive occurrences trips it. The login path
  (always non-blocking) breaks on the very first occurrence instead, since it's small and
  latency-sensitive.
- `VoGroupDataUnusableException` - VO answered but with an unusable payload for one specific
  group's filtered query (e.g. an error envelope). Never counted toward the breaker: a group that
  permanently produces this response must not be mistaken for a VO-wide outage and abort an
  otherwise-healthy batch run.

**`deleted_in_vo` groups are skipped entirely on live sync paths**, not reconciled: verified
against the real API, `GetMembers` for a VO id that no longer exists returns a well-formed `[]`,
indistinguishable by itself from "this group genuinely has zero members right now" - trusting it
would silently wipe real membership for a group that's merely gone from VO's own listing. The
login path (which can never reliably detect a *new* deletion, since its group listing may be
cached) instead treats **any** empty result as untrusted and defers to a later live sync, rather
than consulting `deleted_in_vo` at all.

**New column `vo_group_size`**: VO's own reported member count for a group, distinct from the
existing `vo_member_count` (an NC-side count of *current NC group members* with the VO backend) -
they diverge whenever a VO group member has never logged into NC.

### Group Sync Ledger and Sweep

A per-group dirty/clean sequence ledger (`dirty_seq`/`clean_seq` columns on `user_vo_groups`,
managed by `GroupSyncLedgerService`) is a pure scheduling trigger - "VO reported a membership
change for someone, this group is worth resyncing soon."

- **Writer side**: `UserVOAuth::updateVOMetadata()` marks the symmetric difference of a user's old
  and new VO group IDs dirty, in the same transaction as the metadata write itself - only groups
  whose membership actually changed, not every group the user belongs to. The login path also
  explicitly re-dirties a group itself when its own empty-result-distrust rule (above) skips
  reconciling it, since a VO-side no-op wouldn't otherwise mark it dirty on its own.
- **Reader side**: `GroupSyncService::syncSingleGroupFullLocked()` captures `dirty_seq` right
  after acquiring the group's sync lease (before the live membership fetch), and advances
  `clean_seq` to that value on successful completion - but only if the lease is still held by
  the same token (a sync whose lease was reassigned mid-body can't falsely claim clean), and never
  on the login path (`$mayAdvanceClean`), since a login's fetch may race a slower-propagating VO
  read that a later live sync should still get the chance to confirm.
- **Sweep job**: `lib/Cron/GroupSyncSweepJob.php` runs every 5 minutes (`enable_group_sync_sweep`
  config key, default enabled), resyncing any group where `dirty_seq > clean_seq` through the
  same lease-protected `syncSingleGroupById()` entry point every other caller uses. Costs one
  indexed query and nothing else when nothing is dirty - no backend built, no VO API call. Ordered
  by `last_sync_attempt_at ASC` (stamped on every attempt, success or failure - not `last_synced`,
  which only advances on success), specifically so a permanently-failing group can't camp at the
  head of every batch and starve the rest.
- **Backfill**: `Migration/ForceInitialGroupSweep` (a post-migration repair step) marks every
  pre-existing managed group dirty once on upgrade, so drift that predates the ledger gets
  repaired too, not just drift from then on.

See `GroupSyncLedgerService`'s class doc-comment for the full design.

## Audit Log

A DB-backed audit trail (`user_vo_audit_log` table, `AuditLogService`) for state changes and
failures this plugin is responsible for - not a general activity feed, and deliberately not a log
file. Driving constraint: the production deployment has no direct `nextcloud.log` access without
going through support, so anything worth debugging later needs to be queryable through the DB
access this deployment does have (an admin-UI page here, or direct SQL/`occ`).

**Scope - real state changes and failures, not routine successful no-ops:**
- Login failures (`login_failed`: VO rejected the credentials), logins VO couldn't decide
  (`login_vo_unavailable`: unreachable, HTTP error or unexpected response, with its shape) and
  backend-conflict-blocked logins (not successful logins/revalidations - NC's
  periodic credential-token revalidation calls the exact same code path as a real login with no
  way to tell them apart, so "login succeeded" isn't a meaningful discrete event and would mostly
  be revalidation noise)
- Account created (login or admin-provisioned - both funnel through `Base::insertUserRow()`) and
  account-creation blocked by backend conflict
- The `!duplicate`-marker safety-net firing in `storeUser()` (already logged as a bug signal)
- Group created/deleted, group-creation blocked by backend conflict
- Group membership actually changing (one entry per sync that changed something, not one per
  no-op sync - see `GroupSyncService::syncSingleGroupFullLocked()`)
- Sync failures (user data sync, group sync)
- Config changes (which fields changed, never the password value)
- Daily usage stats that couldn't be saved (`daily_stats_failed`)

**Retention**: `AuditLogCleanupJob` runs nightly, deleting entries older than
`audit_log_retention_days` (default 7, falls back to the default if set to 0 or negative).

**Admin UI**: collapsed-by-default "Advanced: Audit Log" section (same pattern as "Advanced: User
Account Management") - a "Load Recent Entries" button (up to 500, newest first) and a "Download
Full Log (.txt)" link (`AuditLogController::download()`, full log, oldest first, unbounded aside
from retention).

## Usage Statistics

`UsageStatsService` counts active VO members per app, system and browser over 1, 7 and 30 days from
`oc_authtoken` (read directly, no public API lists all tokens) plus each member's last login.
`ClientClassifier` maps a token's name to those categories. `DailyStatsJob` checks every 15 minutes and saves
one snapshot per UTC day in `user_vo_daily_stats` (day, metric, value) while `enable_daily_stats`
is `true` (the default; any other value, `1` too, turns it off); rows are kept forever. The snapshot is taken shortly after midnight UTC (up to about
20 minutes with cron every 5) and dated the day that just ended; its periods count back from midnight. If cron doesn't run within
2 hours, the day is skipped, because the new day's activity would distort it.

- **Privacy:** only totals are stored. The "Show Client Names" list shows names only after
  `ClientClassifier::anonymize()`, never with a uid. It picks out program names and hides the rest;
  keep it that way instead of removing personal parts from the raw name. Accepted: a typed name that
  looks like a program with a version (`Evas-Handy/2.0`) is shown, so that unlisted apps can be spotted.
  Never add uids or raw client names.
- **Periods are stored, not derivable:** distinct members over 30 days can't be computed from daily
  counts, so a new period or category only has data from the day it is added.
- **Renaming a metric** (`UsageStatsService::metricNames()`) drops its history from the CSV; add new
  names instead.
- **Accepted limits:**
  - Browser and system counts are too low for every period: core deletes browser sessions on logout
    or after `session_lifetime`/`remember_login_cookie_lifetime`. The overall active counts can be
    slightly low too, since `lastLogin` is the date of the login, not of the session's last use.
    `app_unknown_*` counts members active by last login only (logged out, session expired, or a client
    that sends the account password without keeping cookies). They are in `system_unknown_*` too, but in
    no browser row.
  - Members first active between midnight and the snapshot (normally minutes, at most 2 hours) count
    for the day before, because a token only has its latest activity.
  - Hand-made or renamed app passwords, and clients `ClientClassifier` doesn't list, count as
    "other" (their system is still read from the name if it says one). iPads in desktop mode count as
    macOS, and background syncing counts as activity.
  - Logins by QR code don't name the app or system unless core's `qrcode_onetime` setting is on (off by
    default in Nextcloud 33, on in 34); `app_qrcode_*` counts them. The token's name is translated, and a few languages (Turkish, Chinese) don't write "QR": "other".
  - Core sets a token's activity when creating it, so an app password or QR code nobody used counts
    for up to 30 days.
  - When core cuts off the end of a long name, Edge and Opera on Android can count as Chrome, and
    DuckDuckGo on iPhones as Safari.
  - A local account with the same uid as a leftover `user_vo` row counts as a member.
  - Hand-made app passwords with a word starting with "QR" count as QR code logins, and tokens core
    creates for webhooks count as activity of the user they belong to.
  - Talk on phones doesn't name the system, so a phone not called iPhone or iPad counts as Android.

## API Integration

### VereinOnline API Authentication

The plugin uses token-based authentication:

```php
$token = 'A/' . $username . '/' . md5($password);
```

### API Endpoints Used

**VerifyLogin** - User authentication:
```
POST {api_url}/?api=VerifyLogin
Authorization: {token}
Content-Type: application/json

{
    "user": "username",
    "password": "password",
    "result": "id"
}
```
Response on success: `["user_id"]`. Wrong credentials: `[""]` (same for an unknown user and a
wrong password, verified against the live API).

**Login outcomes** (`UserVOAuth::checkCanonicalPassword()`): returns the uid on success and `false`
for `[""]` (or a backend conflict). When VO gives no verdict (unreachable, HTTP error,
`{"error": ...}`, any other shape), a user of this backend gets `VoLoginUnavailableException`. This
matters because NC core re-checks the password stored in every app-password token at most every
5 minutes (`Session::checkTokenCredentials()`) and marks the token invalid for good on `false`; an
exception leaves it intact (WebDAV answers 503 with a generic message, clients retry). Same
approach as core `user_ldap`. A fresh browser login for such a user while VO is down shows NC's
503 page with the message and isn't throttled. Any other name gets `false` instead: it has no
tokens to keep, and NC's brute-force throttle must still count e.g. a wrong password for a local
admin account, which NC also passes to this backend.

During an outage:
- `ApiClient::makeRequestWithRetry()` retries once, only when the request never reached VO
  (DNS, connection refused, connect timeout, TLS handshake), within a 15 s total budget. With
  `allow_local_remote_servers` off (the default) NC resolves the host itself and reports a failed
  lookup as `LocalServerException` "No DNS record found"; that lookup runs outside the budget. Read
  timeouts and 5xx are not retried, so a wrong password never counts twice toward a VO lockout.
- `UserVOAuth::checkPassword()` turns `zend.exception_ignore_args` on while it runs: NC logs the
  unfiltered trace of any exception, and NC's callers have the password as an argument.
- NC core calls the backend again with the URL-decoded password after a rejection. If it is the
  same, `UserVOAuth` answers from memory (this request only), so VO counts a typo once.
- VO unreachable (`VoApiUnreachableException`: the request never reached VO, the same failures
  that are retried; decided from cURL's `pretransfer_time`, since its messages differ between
  versions) sets a 60 s "VO down" flag; until it expires logins don't ask VO at all (NC
  keeps re-checking a token on every request until one check succeeds). For the following 15
  minutes only one request at a time asks VO (probe lock: `add()` with a random value, released
  only by its owner); the others get the exception at once, so slow connect timeouts can't use
  up the PHP workers. The very first burst of an outage is not covered.
- Anything after the request was sent (read timeout, connection reset, HTTP error, non-JSON,
  `{"error": ...}`, other shapes) may depend on the request, so it only blocks that login name from
  that client address for 60 s: crafted input can't block everyone, nor the user's own clients
  elsewhere. Then, as above, one request at a time asks VO for that name and address, for 15 minutes
  or until VO gives a verdict. Cost: if VO accepts connections but hangs, each active name and
  address keeps one PHP worker waiting up to 10 s once a minute (more in its first burst). Login
  names or passwords that aren't valid UTF-8 are refused without asking VO.
- `login_vo_unavailable` is audited at most once per 15 minutes. These flags live in
  `LoginBackoffStore`: the distributed memcache, or without one the `user_vo_login_backoff` table
  (atomic via its primary key; expired rows are deleted on the next write). If the store fails,
  logins go on as if no flag were set.
- `VoLoginUnavailableException` is a `HintException`: a browser session due for its re-check gets
  NC's 503 page, on every page (public links and login included) until VO answers. Known trade-off:
  during an outage known names answer 503 and others 401, so usernames can be told apart;
  counting the 503s in the brute-force throttle would throttle legitimate clients after every
  outage.

**GetMember** - Fetch user data:
```
POST {api_url}/?api=GetMember
Authorization: {token}
Content-Type: application/json

{
    "id": "user_id"
}
```
Response: User object with fields `vorname`, `nachname`, `p_email`, `foto`, `gruppenids`, etc.

**GetMembers** - Fetch user list with photo URLs:
```
POST {api_url}/?api=GetMembers
Authorization: {token}
Content-Type: application/json

{}
```
Response: Array of user objects with `fotourl` field containing full photo URLs

## Troubleshooting

### Check Logs

Nextcloud logs are at `data/nextcloud.log`:

```bash
# Search for user_vo entries
grep 'user_vo' data/nextcloud.log
```

Common log messages:
- `"Using configuration from constructor parameters"` - Using config.php
- `"UserVO configuration is incomplete"` - Missing API credentials
- `"API request failed"` - Network/connectivity issues
- `"VereinOnline rejected the credentials"` (info) - Wrong username or password
- `"Unexpected VerifyLogin response from VereinOnline"` - VO answered, but not with an id or `[""]`

### Common Issues

**Users can't log in:**
- Check configuration is complete (API URL, username, password)
- Test API connection in admin interface
- Verify VereinOnline API is accessible
- Check logs for authentication errors

**Display names lost:**
- Verify `backend` field in `user_vo` table matches config
- Check if `user_backends` configuration changed

**Case sensitivity duplicates:**
- Use admin interface duplicate management tools (v0.2.0+)
- See CHANGELOG.md for migration details

## Version History

See [CHANGELOG.md](CHANGELOG.md) for detailed version history.

## License

AGPL-3.0 - See [LICENSE](LICENSE)

## Links

- **GitHub:** https://github.com/bkhoesie/user_vo
- **Issues:** https://github.com/bkhoesie/user_vo/issues
- **Nextcloud App Store:** https://apps.nextcloud.com/apps/user_vo

## Credits

Based on [Nextcloud External User Authentication](https://github.com/nextcloud/user_external) plugin.

Author: Nikolaus Demmel
