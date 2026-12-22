# ePT Code Architecture (PHP 8.4 + Zend Framework 1)

This document describes the high-level structure and execution flow of the ePT codebase.

Reviewed baseline: ePT 7.7.9. See [security controls](security.md),
[the data model](data-model.md) and [the API inventory](api-reference.md) for supporting references.

## Deployment components

```mermaid
flowchart LR
    U[Browser users] -->|HTTPS| W[Web server and PHP application]
    C[API clients] -->|HTTPS| W
    W --> DB[(MySQL)]
    W --> FS[Uploads and generated files]
    CR[Cron and Crunz] --> J[PHP scheduled jobs]
    J --> DB
    J --> FS
    J --> SMTP[SMTP service]
    DB -. backup .-> B[Backup archives]
    FS -. operator-managed backup .-> B
    B -. operator-managed copy .-> O[Off-host backup destination]
```

The application is a modular monolith, not a microservice deployment.
The diagram shows logical components. Actual VM placement, network boundaries and
backup destinations belong in the installation's deployment record.
Backup arrows describe required operational arrangements, not verified running services.

## High-level overview

- Zend Framework 1 (ZF1) MVC app with default module plus `admin`, `api`, and `reports` modules.
- Controllers orchestrate requests and delegate to service classes (`application/services`).
- Service classes use ZF1 `Zend_Db_Table` models (`application/models/DbTable`) and other models.
- Views live under `application/views` and module-specific `application/modules/*/views`, with layouts under `application/layouts`.
- Background work runs via Crunz scheduled jobs in `scheduled-jobs/`.
- Multi-scheme support: DTS, VL, EID, TB, Recency and COVID-19, plus user-configured custom tests (`generic`).

## Entry points

- Web: `public/index.php`
- CLI bootstrap (used by scripts/jobs): `cli-bootstrap.php`
- Scheduled tasks: `scheduled-jobs/ScheduledTasks.php` (Crunz)
- CLI utilities: `bin/*.php`, `db-tools.php`, `runner` (installed as `ept`)

## Request lifecycle (web)

```mermaid
flowchart TD
  A[HTTP Request] --> B[public/index.php]
  B --> C[Zend_Application]
  C --> D[Bootstrap.php]
  D --> E[Front Controller + Router]
  E --> F[Pt_Plugins_PreSetter]
  F --> G[Controller Action]
  G --> H[Application_Service_*]
  H --> I[Model DbTable + Zend_Db]
  I --> J[(MySQL)]
  G --> K[View + Layout]
  K --> L[HTTP Response]
```

### Bootstrap responsibilities

- Loads configuration from `application/configs/application.ini`.
- Starts session, sets timezone, initializes CSRF token.
- Configures routes for captcha, downloads (`d/:filepath` and signed `dl/:token`) and the Scheme Config hub (`admin/scheme-config/:scheme`).
- Sets a default metadata cache for `Zend_Db_Table`.
- Initializes translation (`application/languages`).

### Front controller plugin

- `library/Pt/Plugins/PreSetter.php` enforces:
    - CSRF checks on requests.
    - Authentication rules for default vs admin/report modules.
    - Layout switching for admin/report contexts.

## Security

### CSRF protection

`Application_Service_SecurityService` handles CSRF tokens:

- Generates 64-character tokens via `bin2hex(random_bytes(32))`.
- Stored in session namespace `csrf`.
- Validates POST/PUT/PATCH/DELETE requests using timing-safe `hash_equals()`.
- Token source: `X-CSRF-Token` header or `csrf_token` POST parameter.
- Exempt: CLI requests, XHR, API module, error controller, non-modifying methods and requests without a session token.

### Authentication

Session-based authentication using `Zend_Session_Namespace`:

- **Data managers** (participants): `datamanagers` session namespace.
- **Administrators**: `administrators` session namespace.
- Features:
    - Email verification workflow.
    - Login attempt ban system (configurable temp/permanent bans).
    - Force password reset capability.
    - CAPTCHA verification before login.
    - Session tracking via `UserLoginHistory`.
    - A 480-minute (8-hour) web inactivity timeout by default. `session.idleMinutes` in `application.ini` sets it, within 10 to 480 minutes. Participant impersonation defaults to a 15-minute idle timeout.

### Authorization

`Pt_Plugins_PreSetter` enforces access control:

- Frontend access requires `datamanagers` session.
- Admin module access requires `administrators` session.
- The request plugin allows authenticated administrators through to frontend `response` and `assay-formats` actions. Controller-level privileges still require separate review.
- Unauthenticated users redirected to login.
- Frontend login check skipped for: `shipment-form`, `auth`, `download`, `error`, `index`, `captcha` and `common` controllers, and `participant/download-file`.
- A data manager can open only the labs mapped to them. `Pt_Plugins_PreSetter::participantScopeAllowed()` checks every lab or shipment-map id in a frontend request.

### Input validation

- `Pt_Commons_MiscUtility`: Sanitization utilities.
    - `sanitizeFilename()`: Regex-based filename sanitization.
    - `toUtf8()`: Recursive UTF-8 encoding conversion.
    - `cleanString()`: Removes invisible Unicode characters, BOM, ZWSP.
- `Application_Service_Common::parseRecipients()`: Email validation with comma/semicolon splitting.
- Email validation via `filter_var(FILTER_VALIDATE_EMAIL)`.

## Modules and controllers

- Default module controllers live in `application/controllers`.
- Module controllers live in `application/modules/{admin,api,reports}/controllers`.
- Common patterns:
    - Controllers call service layer classes like `Application_Service_Common`, `Application_Service_Shipments`.
    - Services call `Application_Model_DbTable_*` for persistence.

## Service layer

- Located in `application/services/`.
- Contains business logic for:
    - Shipments, participants, evaluations, reports, security, etc.
- Encourages reuse across web, API, and scheduled jobs.

## Data access

- `application/models/DbTable/*` uses `Zend_Db_Table_Abstract` conventions.
- Configured via `resources.db.*` in `application/configs/application.ini`.
- Database schema and utilities live under `database/` and `db-tools.php`.

## Error handling and logging

### Error controller

`application/controllers/ErrorController.php` handles application errors:

- **404 errors**: `EXCEPTION_NO_ROUTE`, `EXCEPTION_NO_CONTROLLER`, `EXCEPTION_NO_ACTION`. These dead-route errors are not logged.
- **Other errors**: the HTTP code a `Zend_Controller_Action_Exception` carries (400–599), otherwise 500.
- Logs errors with priority levels (NOTICE below 500, CRIT for 500 and above), with a short error ID shown on the page.
- Conditionally displays stack traces based on `displayExceptions` config.

### Logging

`library/Pt/Commons/LoggerUtility.php` provides application logging via Monolog:

- Rotating file handler with 30-day retention.
- Log files: `/logs/logfile.log`, and `/logs/client.log` for browser errors, with date format `Y-m-d`.
- Fallback to stderr if logs directory not writable.
- Static methods: `logError()`, `logWarning()`, `logInfo()` and `logClientError()`.
- Auto-captures caller file/line information via backtrace.

## Caching

### File-based cache (default)

Configured in `application/Bootstrap.php`:

- Backend: File-based (`application/cache/`).
- Lifetime: Extended (7200000000 seconds).
- Used for `Zend_Db_Table` metadata caching.

### Redis cache (optional)

`library/Pt/Cache/Backend/Redis.php` provides Redis caching:

- Custom `Zend_Cache` backend implementation.
- Tag-based caching support.
- TTL management via Redis expiration.
- Transaction support (`multi()`/`exec()`).
- Key prefixing for namespace isolation.

## Configuration

- `application/configs/application.ini`:
    - ZF1 bootstrap settings, DB connection, module paths, mail settings.
- Database tables `global_config` and `scheme_config`:
    - Settings changed from the admin pages: organisation details, locale, and each scheme's evaluation thresholds. `config.ini` is retired.
- `constants.php`:
    - Global paths and version.

## Scheduled jobs

Crunz executes task definitions in `scheduled-jobs/ScheduledTasks.php`.

```mermaid
flowchart TD
  A[Cron: vendor/bin/crunz schedule:run] --> B[Crunz Schedule]
  B --> C[scheduled-jobs/*.php]
  C --> D[cli-bootstrap.php]
  D --> E[Application_Service_*]
  E --> F[DbTable + Zend_Db]
  E --> G[Filesystem outputs]
  E --> H[Email notifications]
```

### Job schedule

| Job | Frequency | Purpose |
|-----|-----------|---------|
| `generate-shipment-reports.php` | Every minute | Report generation |
| `execute-job-queue.php` | Every minute | Job queue processor |
| `send-emails.php` | Every minute | Email queue processor |
| `reset-stale-jobs.php` | Every 15 min | Stale job recovery |
| `db-tools backup` | Daily 00:45 | Database backup |
| `db-tools purge-binlogs` | Daily 04:05 | MySQL binary log cleanup |
| `backup-config.php` | Sunday 01:00 | Snapshot `application.ini` |
| `housekeeping.php` | Daily 03:30 | Prune eligible records and temporary files |
| `check-participant-emails.php` | Every 4 hours at minute 15 | Validate participant and data-manager email addresses |
| `process-bounces.php` | Every 30 minutes | Process configured bounce inbox |
| `process-shipment-deadlines.php` | Every minute | Close eligible shipments and queue evaluation |
| `check-mail-setup.php` | Every 10 minutes | Sign in to the mail server; pause sending while it fails |
| `dispatch-scheduled-emails.php` | Every minute | Queue Email Participants messages whose time has come |
| `ptcc-auto-mapping.php` | Daily 02:20 | Map PTCCs to the labs in their areas |

Schedules use the configured timezone. See [storage and retention](data-lifecycle.md)
for cleanup scope and [troubleshooting](troubleshooting.md) for execution checks.

### Job queue

`Application_Model_DbTable_ScheduledJobs` manages the `scheduled_jobs` table:

- Statuses: `pending` → `processing` → `completed`. `execute-job-queue.php` marks a job `failed` when its command is invalid or its script exits with an error. An admin can cancel a pending job, which sets it to `cancelled` (`Application_Service_Evaluation`).
- Jobs scheduled via: `scheduleCertificationGeneration()`, `scheduleEvaluation()`, `scheduleCertificateDistribution()`.
- `execute-job-queue.php` fetches pending jobs (FIFO) and executes via shell.
    It claims a job only while its status is still `pending`.

### One job per shipment

A shipment has at most one evaluation or report job at a time.
Different shipments run side by side.

- `Application_Service_Evaluation::activeShipmentJob()` finds the
    queued or running job. It reads `scheduled_jobs` for evaluations
    and `queue_report_generation` for report and finalize jobs.
- `scheduleEvaluation()` and `queueReportsGeneration()` return a
    busy answer `{busy, canReplace, message}` instead of queueing.
    The page asks the admin, then posts again with `replace=1`.
- A running evaluation is never stopped. A report job is stopped
    by a conditional status update. The worker checks for it between
    batches and exits without writing anything.
- `stopShipmentJob()` restores the shipment status. The listing
    pages and Job Tracking both use it.
- A pending job older than 2 hours, or an evaluation that started
    more than 2 hours ago, no longer blocks the shipment.
    `reset-stale-jobs.php` fails a report job with no heartbeat for
    5 minutes.

Terminal runs follow the same rule. `evaluate-shipments.php -s <id>`
and `generate-shipment-reports.php --shipment <id>` refuse a
shipment that has a job queued or running. Add `--force` to run
anyway.

## Email infrastructure

### Email queue

`Application_Model_DbTable_TempMail` manages the `temp_mail` table:

- Statuses: `pending` → `picked-to-process` → `sent`/`failed`. `skipped` marks mail that was blocked or waited more than 7 days. Older rows may carry `not-sent`. Pausing an in-flight participant email moves its `pending` rows to `held`; resuming moves them back to `pending`. Cancelling it moves `pending` and `held` rows to `cancelled` (`Application_Service_Participants`, `Application_Model_DbTable_EmailParticipants::moveQueuedMessages()`).
- Failure types: `smtp-auth`, `connectivity`, `bad-recipient`, `rate-limit`, `content`, `other`.

### Email sending

`scheduled-jobs/send-emails.php` processes the email queue:

- Uses Symfony Mailer (replaces Zend_Mail).
- Batches recipients (To + Cc + Bcc) up to 100 per email.
- File-based lock (`/tmp/ept_mail_cron.lock`) with 10-minute TTL.
- Attachments: 15MB per file limit, 22MB total per message.

### Configuration

All mail settings live in `application.ini`, never in the database, so a
production dump restored elsewhere carries no SMTP login.
`Application_Service_Common::getMailSettings()` is the one reader; the
Global Config page writes the same keys through `updateMailSettings()`.

```ini
email.host = "smtp.example.com"
email.config.port = "587"
email.config.ssl = "tls"
email.config.auth = "login"
email.config.username = "..."
email.config.password = "..."
email.fromName = "ePT System"
email.fromEmail = "..."   ; defaults to the username
email.cc = ""
email.bcc = ""
```

### Health monitoring

`Application_Service_Common::getEmailQueueHealth()` tracks failure rates:

- Configurable window (default 7 days).
- Severity levels: ok, warning (>5%), critical (>15%).

## API module

### Structure

API controllers in `application/modules/api/controllers/`:

- `LoginController`: Authentication, password reset.
- `ShipmentsController`: Shipment data endpoints.
- `ParticipantController`: Participant data endpoints.
- `InitController`: Initialization/setup.
- `AggregatedInsightsController`: Analytics/reporting.

### Response format

- Most data actions serialize JSON. Participant report download actions render views.
- Request parsing: `json_decode(file_get_contents('php://input'))`.
- Response: `json_encode($result, JSON_PRETTY_PRINT)`.

### API services

`Application_Service_ApiServices` provides:

- Authentication via `authToken`.
- Result marshaling for DTS, VL, EID and custom tests. Dedicated response actions for other schemes are absent from the current controller inventory.
- Reference data: test kits, possible results, not-tested reasons. Recency possible results are returned under the `dts` key.

Authentication checks differ by endpoint. The module does not provide one uniform
authentication guard. See [API boundaries](api-reference.md#integration-boundaries).

## Database migrations

### Migration system

`bin/migrate.php` handles database migrations:

- SQL-based migrations in `database/migrations/`.
- Version tracking via `system_config.app_version`.
- Uses `version_compare()` to run migrations at or above the current database version, including replay of the current version.
- Idempotent DDL helper functions.
- Flags: `-d` (dry run), `-y` (auto-continue), `-q` (quiet), `-v VERSION` (starting version), `--status` (migration status).

### Run-once scripts

`bin/run-once.php` executes one-time setup scripts:

- Tracking table: `run_once_scripts`.
- Idempotent execution prevention.

## Library and helpers

- Custom libraries live under `library/Pt`.
- Notable areas:
    - `Pt/Plugins` (request-level hooks)
    - `Pt/Helper/View` (view helpers)
    - `Pt/Reports` (report generation helpers)
    - `Pt/Commons` (utilities: logging, sanitization)
    - `Pt/Cache` (Redis backend)

## Assets and public files

- Public entry and assets under `public/`.
- Uploads and temporary files under:
    - `public/uploads`
    - `public/temporary`

## Directory map

```
application/
  Bootstrap.php           # Application initialization
  cache/                  # File-based cache storage
  configs/
    application.ini       # ZF1 settings, DB, mail
  controllers/            # Default module controllers
  languages/              # Translation files
  layouts/                # View layouts
  models/
    DbTable/              # Zend_Db_Table models
  modules/
    admin/                # Admin panel module
    api/                  # REST API module
    reports/              # Reports module
  services/               # Business logic layer
  views/                  # View scripts

library/
  Pt/
    Cache/                # Redis cache backend
    Commons/              # Utilities (logging, misc)
    Helper/               # View helpers
    Plugins/              # Controller plugins
    Reports/              # Report generation

public/
  index.php               # Web entry point
  assets/                 # Static assets
  uploads/                # User uploads
  temporary/              # Temporary files

scheduled-jobs/
  ScheduledTasks.php      # Crunz schedule definitions
  *.php                   # Individual job scripts

database/
  migrations/             # SQL migration files

bin/
  migrate.php             # Migration runner
  run-once.php            # One-time script runner
  *.php                   # CLI utilities

logs/                     # Application logs
```

## Testing

The repository includes evaluator harnesses in `test-harness/` for selected DTS algorithms and qualitative
custom tests. `composer test` runs the regression checks in `tests/`: commit SHA, DataTable and schema healing.
It also includes PHPStan and coding-style checks.
These do not establish full application coverage or deployment acceptance.
See [the validation package](validation.md) for coverage, limitations and proposed acceptance cases.

## Notes for maintainers

- ZF1 modules share the same services/models; avoid duplicating business logic in controllers.
- Prefer adding new shared behavior in `application/services` and keep controllers thin.
- Use `cli-bootstrap.php` for any new CLI tooling that needs ZF1 configs/services.
- The codebase integrates modern libraries (Monolog, Symfony Mailer) alongside ZF1 components.
- All background processing is cron-based (no daemon workers).
- Web authentication uses sessions. API services use application-specific token handling rather than OAuth/JWT.
