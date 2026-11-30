<?php
/**
 * PrintFree — application configuration.
 *
 * Everything here is safe to edit by hand. The site installs its own
 * tables and demo data on first load, so you can upload the folder and go.
 */

declare(strict_types=1);

/* -------------------------------------------------------------------------
 |  Site
 * ---------------------------------------------------------------------- */

const APP_NAME    = 'PrintFree';

// Shown centred in the site footer. Bump on every push so the live site
// makes it obvious which build is deployed (1.0.0 → 1.0.1 → 1.0.2 …).
const APP_VERSION = '1.17.32';
const APP_TIMEZONE = 'UTC';

// Set to true only while developing: it prints PHP errors into the page.
const APP_DEBUG = false;

// Leave blank to detect the address automatically. Set it if the site lives
// behind a proxy or you want absolute links, e.g. 'https://print.example.com'.
const APP_URL = '';

/* -------------------------------------------------------------------------
 |  Database
 |
 |  Non-secret connection details for the live cPanel MySQL database.
 |  The password belongs in includes/config.local.php, which is gitignored
 |  and overrides these defaults. Copy config.local.example.php to create it.
 |  This file therefore stays safe to publish.
 |
 |  MySQL is the only supported database. If the password file is missing or
 |  MySQL is unreachable, the site returns a 503 page instead of falling back.
 * ---------------------------------------------------------------------- */

$dbConfig = [
    'host'   => 'localhost',
    'port'   => 3306,
    'name'   => 'snapprin_snapprints',
    'user'   => 'snapprin_snapprints',
    'pass'   => '',
];

$configLocal = __DIR__ . '/config.local.php';
if (is_file($configLocal)) {
    $overrides = require $configLocal;
    if (is_array($overrides)) {
        $dbConfig = array_replace($dbConfig, array_intersect_key($overrides, $dbConfig));
    }
}

define('DB_DRIVER', 'mysql');
define('DB_HOST', (string) $dbConfig['host']);
define('DB_PORT', (int) $dbConfig['port']);
define('DB_NAME', (string) $dbConfig['name']);
define('DB_USER', (string) $dbConfig['user']);
define('DB_PASS', (string) $dbConfig['pass']);

/* -------------------------------------------------------------------------
 |  Uploads
 * ---------------------------------------------------------------------- */

const MAX_UPLOAD_MB = 10;

// An order can hold up to 100 photos. The browser may select them all at once;
// they are uploaded in batches of at most 10 so one request stays inside PHP's
// post size and memory limits.
const MAX_PHOTOS_PER_ORDER = 100;
const MAX_PHOTOS_PER_BATCH = 10;

// Stop a single order from growing without bound. 0 disables the cap.
const MAX_ORDER_STORAGE_MB = 5000;

// Printing and status checks work through a slice per request, then ask the
// admin to continue, so a 100-photo order cannot time out one request.
const STATUS_BATCH_MAX = 25;
const STATUS_BATCH_SECONDS = 20;

// Strict print sequencing. The worker sends one photo, waits for the printer
// to report it finished, then sends the next — so sheets come out in order and
// a second order cannot start until the first is complete.
// A longer slice means one cron tick can print several sheets instead of
// sending one and leaving the printer idle until the next tick.
const PRINT_SEQUENTIAL_SECONDS = 900;
const PRINT_POLL_SECONDS      = 5;   // while a sheet has just started
const PRINT_POLL_FAST_SECONDS = 60;  // poll every PRINT_POLL_SECONDS for this long
const PRINT_POLL_SLOW_SECONDS = 20;  // the long middle: stay light while the route to Epson is fragile
// A High-quality 4 x 6 sheet finishes at about three minutes, so only the last
// stretch is polled closely: enough to start the next sheet within seconds,
// without multiplying connections through an edge that is still dropping some.
const PRINT_POLL_TAIL_START_SECONDS = 140;
const PRINT_POLL_TAIL_END_SECONDS   = 260;  // longer sheets fall back to the slow interval
const PRINT_POLL_TAIL_SECONDS       = 5;

// How long the dashboard reuses a printer status before asking Epson again.
const PRINT_STATUS_CACHE_SECONDS = 45;

// Queue monitoring. The watchdog runs separately from the print worker so it
// can still alert when the worker itself has stopped.
// A photo still reported as printing after this long is treated as stuck: the
// worker fails it so the order can be retried instead of waiting for ever.
// The longest normal job (A4 photo, high quality) finishes well inside this.
const PRINT_JOB_STUCK_MINUTES = 45;

// Printing stops by itself when the printer reports an empty tray, empty ink or
// a jam, so the queue does not feed more photos into a printer that would fail
// them. The operator is emailed once, then reminded while it lasts.
const PRINT_SUPPLY_REMINDER_MINUTES = 60;

// No Epson call reports "paper loaded", so a paper or ink hold tries one sheet
// at this interval: it prints if the tray was filled, or fails again with the
// same reason and re-arms the hold. Loading paper needs no button press.
const PRINT_SUPPLY_RETRY_MINUTES = 10;

// Epson can accept a job and then never start it (printer offline, out of ink,
// paper or attention on its panel). Normal sheets start in seconds, so a job
// still waiting after this long means the printer is refusing work: the sheet
// goes back in the queue and the queue is held instead of waiting for the
// 45-minute stuck-job timeout and failing the photo.
const PRINT_START_WAIT_MINUTES = 3;

// Automatic approval. An order is accepted as soon as its upload finishes; this
// is the fallback for an upload that never sent its last batch (a failed batch,
// a closed tab), measured from the order's last change so a slow multi-batch
// upload is never grabbed halfway through.
const ORDER_AUTO_APPROVE_GRACE_MINUTES = 10;

// Recorded as the actor on an order's acceptance event when the site approved
// it itself, so the admin can tell those orders from ones approved by hand.
const AUTO_APPROVER_ACTOR = 'SnapPrints';

// Fallback sheet time when no completed sheets have been measured yet. High
// quality 4 x 6 measures 165-199 s on this printer.
const PRINT_ESTIMATE_SECONDS = 185;

// Backups. A nightly gzipped SQL dump is written to a folder outside the web
// root; only the newest few are kept so the host's disk does not fill up.
const BACKUP_KEEP_FILES       = 10;

const PRINT_QUEUE_STALE_MINUTES = 10;
// While a run holds the lock, the worker refreshes a liveness timestamp on every
// loop iteration and inside slow Epson transfers. Older than this and the run
// is treated as hung, whatever its slice deadline says.
const PRINT_QUEUE_LIVENESS_SECONDS = 60;
const PRINT_QUEUE_ORDER_STALL_MINUTES = 20;
const PRINT_QUEUE_WATCHDOG_STALE_MINUTES = 15;
const PRINT_QUEUE_ALERT_COOLDOWN_MINUTES = 60;

// Epson outages. The worker itself emails when Epson has been unreachable this
// long and orders are waiting, reminds while it lasts, and sends one recovery
// note when it answers again. A send that cannot connect is retried inside the
// same run, so printing restarts the moment the connection comes back instead
// of waiting for the next cron tick.
const EPSON_OUTAGE_ALERT_MINUTES    = 10;
const EPSON_OUTAGE_REMINDER_MINUTES = 60;
const PRINT_TRANSPORT_RETRIES       = 2;


/* -------------------------------------------------------------------------
 |  Epson Connect API v2
 |
 |  Credentials are entered in Admin → Settings so they never sit in code.
 |  These are the fixed Epson endpoints from the v2 documentation.
 * ---------------------------------------------------------------------- */

const EPSON_AUTH_URL = 'https://auth.epsonconnect.com';
const EPSON_API_URL  = 'https://api.epsonconnect.com/api/2';
// Epson calls are slow from shared hosting, and uploads move the whole photo in
// one request, so both get a long timeout and are retried on a transport error.
const EPSON_TIMEOUT        = 90;

// A worker run legitimately holds the lock for a whole send slice plus the
// status batch and a few Epson timeouts, which is longer than the stale
// threshold. The run publishes this budget as a deadline so a long healthy run
// reads as working rather than stopped. Defined after EPSON_TIMEOUT: a constant
// cannot use one declared later in this file.
const PRINT_SLICE_BUDGET_SECONDS = PRINT_SEQUENTIAL_SECONDS + STATUS_BATCH_SECONDS + (3 * EPSON_TIMEOUT) + 180;
const EPSON_CONNECT_TIMEOUT   = 20;  // TCP retransmits need longer than 10 s
const EPSON_CIRCUIT_SECONDS   = 60;  // fail-fast window after repeated transport failures
const EPSON_CIRCUIT_THRESHOLD = 2;   // consecutive failures that open the circuit
const EPSON_LOG_LIMIT         = 40;  // recent Epson requests kept for diagnostics
const EPSON_UPLOAD_TIMEOUT = 120;
// Epson answers on many CloudFront edge addresses. This server has been unable
// to reach the edge its own DNS returns (108.139.29.x: every connection timed
// out) while other Epson edges answered in under a second, so a reachable edge
// is tried, and remembered, when the resolved one cannot be reached at all.
const EPSON_EDGE_FALLBACK_IPS = ['52.85.129.2', '52.85.129.3', '52.85.129.9', '52.85.129.33'];
const EPSON_PRINTER_MODEL = 'Epson ET-2926';

// Millimetres a borderless print takes off each edge (the printer's own
// expansion so ink reaches the paper edge). Photos are prepared with this much
// mirrored bleed around the sheet, so that trim never reaches the picture.
const PRINT_BLEED_MM = 3.0;
