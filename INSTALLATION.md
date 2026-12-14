# Local XAMPP Installation

The tested local versions are 64-bit PHP 8.0.30, MariaDB 10.4.32, and XAMPP Apache 2.4.58. These are a local baseline, not a public hosting recommendation. Use security-supported host versions and revalidate them as described in `PUBLIC_LAUNCH.md`. The current checkout is `C:\Users\Nada Hossam\Downloads\bidsquare full`; older `D:\BidSquare` paths are historical examples. Commerce calculations require 64-bit integers; PHP needs PDO MySQL, fileinfo, session, and image inspection.

Database creation/migrations and external machine changes require separate approval under `AGENTS.md`. Actual local test execution is recorded in `TESTING.md`; setup commands below are not evidence they were applied. The user chose a real public store and has not yet purchased domain/hosting or a merchant account. Current Apache/TLS/task findings are in `APACHE_DEPLOYMENT_REVIEW.md`. Preserve the existing private `.env` and populated database.

## 1. Configure environment

```powershell
Set-Location 'C:\Users\Nada Hossam\Downloads\bidsquare full'
if (-not (Test-Path -LiteralPath .env)) { Copy-Item .env.example .env }
```

Generate a private 32-byte application key and place its 64 hexadecimal characters in `.env` as `APP_KEY`:

```powershell
& 'C:\xampp\php\php.exe' -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
notepad .env
```

Set `APP_URL=http://bidsquare.local` for the Apache virtual host or `http://127.0.0.1:8080` for the PHP development server. Set `DB_PASSWORD` for the local MariaDB account. `.env` is ignored by Git; do not commit it or reuse local values in production.

`AUTH_LOGIN_MAX_ATTEMPTS`, `AUTH_LOGIN_WINDOW_SECONDS`, and `AUTH_LOGIN_BLOCK_SECONDS` configure login and reset-request throttling. Defaults are 5, 900, and 900 seconds. APP_KEY protects email/IP rate-limit bucket hashes.

`MAX_REQUEST_BODY_BYTES` bounds ordinary request bodies (1 MiB by default). Product images are sent one per request; `MAX_UPLOAD_REQUEST_BYTES` bounds the multipart request (6 MiB by default). In `C:\xampp\php\php.ini`, ensure `upload_max_filesize = 5M`, `post_max_size = 6M`, and `max_file_uploads = 1`. These PHP limits must agree with the application limits. For Apache, apply PHP configuration through the XAMPP PHP configuration and restart Apache only during an approved maintenance step. For the built-in development server, use `-d upload_max_filesize=5M -d post_max_size=6M -d max_file_uploads=1` in its launch command.

The larger multipart allowance applies only to `POST /products/images/add`; other routes retain the ordinary limit. Multipart submissions without a positive numeric Content-Length, above the applicable limit, or with Transfer-Encoding return generic HTTP 413. Raw input is read in bounded chunks. PHP can parse multipart uploads before application code runs, so the deployment web server must also bound actual body bytes and reject ambiguous request framing before passing requests to PHP. These server/PHP settings and chunked/false-length rejection require separate deployment verification; no machine configuration was changed by the source review.

## 2. Create and migrate the database

For verification, use only a dedicated database named `bidsquare_test`; do not use the default or any existing `bidsquare` database. Confirm the target does not already exist before creating it, and use a database account restricted to `bidsquare_test`. Follow [the migration preflight and recovery procedure](database/migrations/README.md) before applying migrations. Each migration is one-time and MariaDB commits DDL statements individually; take a backup first and never rerun a partially applied migration.

```powershell
Get-Content database\migrations\001_phase3_authentication.sql -Raw | & 'C:\xampp\mysql\bin\mysql.exe' -h 127.0.0.1 -u bidsquare_test_app bidsquare_test
Get-Content database\migrations\002_marketplace_listings.sql -Raw | & 'C:\xampp\mysql\bin\mysql.exe' -h 127.0.0.1 -u bidsquare_test_app bidsquare_test
```

Use the approved secret prompt or credential mechanism; never put a password in a command line or committed file. Confirm the selected database before each import. On a newly approved empty database, apply and fully verify each migration before proceeding, in order: 001 authentication, 002 catalog, 003 auctions, 004 orders, 005 community, 006 auction estimates, 007 product attributes, 008 listing delivery options. The current source requires all eight. The existing local database was already compared with 001 through 008; do not rerun these migrations there. Run later SQL files individually through the same approved client procedure. Check the client exit code and stop on any error; never run the next migration after an incomplete one. Do not use `IF NOT EXISTS`, drop tables, or adopt an existing schema. No migration creates an administrator or hardcoded users. Consult `database/migrations/README.md` for every object affected, especially migration 004's change to the existing stock CHECK.

## 3. Configure Apache

The repository's `apache/bidsquare-vhost.conf` sets `D:/BidSquare/public` as the document root, disables directory listing, rewrites requests to `index.php`, and denies access to storage. To apply it, an administrator must separately include it from XAMPP's `httpd-vhosts.conf` and map `bidsquare.local` in the Windows hosts file as described in that project-specific virtual-host file. These are external machine settings and are not changed by this project setup.

Restart Apache through the XAMPP Control Panel after an administrator applies those settings. Do not point the document root at the project root.

## 4. Provision the first administrator

Register the intended administrator through `/register`, then use an interactive local PowerShell terminal:

```powershell
Set-Location 'C:\Users\Nada Hossam\Downloads\bidsquare full'
& 'C:\xampp\php\php.exe' bin\assign-role.php --bootstrap-admin USER_ID
```

Replace `USER_ID` with the intended account ID and type the exact confirmation prompt. This succeeds only when no administrator role is assigned. Later role changes require an existing administrator actor ID and explicit confirmation:

```powershell
& 'C:\xampp\php\php.exe' bin\assign-role.php --actor ADMIN_ID --target USER_ID --role seller
```

Role grants are checked and recorded transactionally. Support and administrator roles are separate.

## 5. Run locally

With Apache and MariaDB started manually in XAMPP Control Panel, browse to:

```text
http://bidsquare.local/
http://bidsquare.local/health
```

For a local PHP-server UI check without changing Apache configuration:

```powershell
Set-Location 'C:\Users\Nada Hossam\Downloads\bidsquare full'
& 'C:\xampp\php\php.exe' -d display_errors=0 -d upload_max_filesize=5M -d post_max_size=6M -d max_file_uploads=1 -S 127.0.0.1:8080 -t public public\index.php
```

Open `http://127.0.0.1:8080/`. Authentication pages require the Phase 3 migration and reachable MariaDB. The health route returns generic 200/503 JSON and does not reveal connection details.

## Password reset in local development

The web forgot-password page explicitly says delivery is unavailable and links to account-recovery help; it does not offer a nonworking send form or create tokens. An approved delivery provider is still required for production. Local reset delivery requires a local environment and interactive CLI input/output. For local development, use the interactive CLI command:

```powershell
Set-Location 'C:\Users\Nada Hossam\Downloads\bidsquare full'
& 'C:\xampp\php\php.exe' bin\request-password-reset.php
```

Enter the account email at the prompt. A valid local reset link is displayed only to an interactive terminal, with its token in the URL fragment. Do not redirect this output, enable terminal transcription, or copy the token to a file/log. The CLI adapter refuses noninteractive input/output; the web bootstrap supplies no reset-delivery adapter. Production has no delivery provider and creates no token.

The storage ACL remediation remains pending by default. Reset-token delivery does not use storage. Do not put uploads or other sensitive files in `storage/uploads` until the runtime identity and ACL plan are reviewed, approved, and verified. Session payloads are stored in the database, not filesystem session files.

For the current local test environment only, the user approved retaining its existing ACL after confirming the PHP development-server identity and passing a temporary create/read/delete probe. Its untracked `.env` has `UPLOAD_STORAGE_VERIFIED=true`; no ACLs were changed. This does not close Apache/deployment ACL remediation or authorize uploads in another environment.

## 6. Approved delivery fees

For a new approved installation, an administrator opens `/admin/manage?section=regions` and enters owner-approved Egyptian regions and EGP fees. Schema migrations do not seed delivery rates. The existing local test database already has 27 active trial governorates (EGP80-140), verified read-only on 2026-12-13; do not overwrite them or mistake them for confirmed carrier quotations. Fixed checkout and winner delivery confirmation fail closed without an active region. Later changes preserve existing order snapshots.

## 7. Upload permission gate

Keep `UPLOAD_STORAGE_VERIFIED=false` until Apache's runtime identity is established and `STORAGE_ACL_REMEDIATION.md` is reviewed, approved, and verified. Writability alone is not approval. After authorized remediation/non-executable-storage verification, explicitly enable the private environment flag and run authorized upload checks. No ACL changes are automatic.

## 8. Auction/order maintenance

The current project directory is `C:\Users\Nada Hossam\Downloads\bidsquare full`; the earlier `D:\BidSquare` examples are deployment examples. The scheduler preparation script resolves its own project directory, including spaces, and uses absolute paths. Moving this directory after installation requires reviewing and replacing the task separately.

Only after approved and verified migrations, the bounded worker may be run manually:

```powershell
Set-Location 'C:\Users\Nada Hossam\Downloads\bidsquare full'
& 'C:\xampp\php\php.exe' bin\maintenance.php --batch=50
```

It finalizes at most 50 due auctions, expires at most 50 unpaid orders, and considers at most 50 ending-soon auctions per invocation; the batch range is 1–200. Alert candidates must have active watchers/bidders still awaiting that auction's alert. Already-notified audiences do not consume the auction limit, and new watchers may receive their one alert on a later pass. Each auction's delivery is transactional and rechecks listing, seller, category, recipient, and deadline eligibility; recipient count per considered auction is not capped by the auction batch size. Worker and lazy request paths share idempotent lifecycle services. A database advisory lock prevents concurrent maintenance workers for the same database; the second worker skips immediately with exit code 0 and JSON `status=skipped`. The lock is released in `finally` and also when the nonpersistent database connection closes. InnoDB lock waits are limited to five seconds per attempt; service retries remain bounded to three attempts. Records completed before a later failure remain committed.

`php bin/maintenance.php --help` prints usage before loading `.env`, creating a logger, or connecting to the database. Invalid arguments return exit code 2 without operational work. Completion prints JSON counts. Each lifecycle stage is attempted independently, so a failing auction pass does not prevent order expiry. A failed stage has a `null` count (some records may already have committed) and is named in `failed_stages`; operational/lock cleanup failure returns exit code 1 with a generic message and exception class in the private logs. Never rerun migrations to repair a worker failure.

Windows Task Scheduler configuration requires separate approval. Current read-only inspection found an existing disabled `BidSquare Maintenance` task with current workspace paths and a previous database connection failure. Inspect that task; do not replace or duplicate it. A public Linux host needs its own cron/service, not activation of this local task. For a genuinely new local installation, the following command prints the proposal without registering a task, starting a worker, reading secrets or changing persistent execution policy:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File '.\bin\install-maintenance-task.ps1'
```

The action invokes Windows PowerShell with `-NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden`, which runs `bin\maintenance-runner.ps1`; that runner launches the approved `C:\xampp\php\php.exe` with `-WindowStyle Hidden`, `-d display_errors=0 -d max_execution_time=240`, the absolute maintenance path, and `--batch=50`. `-ExecutionPolicy Bypass` applies only to the launched PowerShell process, allowing these reviewed local scripts to run under a local AllSigned default. It does not call `Set-ExecutionPolicy`, change CurrentUser/LocalMachine policy, or override MachinePolicy/UserPolicy enforced by Group Policy. PHP's execution limit counts elapsed time on Windows. Task and worker use the project working directory. The task repeats every minute indefinitely, uses `IgnoreNew` for overlapping runs, has a five-minute execution limit in addition to PHP's four-minute limit, and runs under the current user with limited privileges and interactive logon. It needs that user to remain logged on and MariaDB to remain available. It does not store a password or configure servers. Verify that identity's access to the private `.env` and logs before approval; a server task that must run while logged off needs a separately approved identity/configuration.

Only after separate scheduling and worker-execution approval, install the reviewed task using:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File '.\bin\install-maintenance-task.ps1' -Install
```

Installation refuses to overwrite an existing `BidSquare Maintenance` task. Its first run is approximately one minute after registration; installing it authorizes recurring database maintenance. Add `-WhatIf -Install` to the plan command to describe registration without performing it. Persistent Windows execution policy changes require separate configuration approval; the commands above use only a process-scoped override. If Group Policy blocks execution, stop for administrator review instead of changing it. No task has been installed or worker run by this source change.

After approved installation, Task Scheduler's Last Run Result is 0 for completed/skipped work and 1 for a worker/runner failure; inspect private application logs on failure. The runner propagates PHP's exit code. A timeout can interrupt a batch after some records committed; shared lifecycle transactions allow subsequent runs to continue safely. Provision enough invocations to clear backlogs within the approved batch bounds. Production reset email and real payments are outside this academic simulation.

## 9. Verification approval

Follow `TESTING.md` for executed local suites and exact scope. Test execution was explicitly authorized on 2026-12-13; migrations and external configuration still have separate boundaries. New host versions, HTTPS, uploads, scheduling and real payment integration need their own observed verification. Source installation is not a verified public store.
