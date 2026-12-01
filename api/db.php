<?php
// Fudgio data layer (PHP + PDO). Connects to MySQL (your Google Cloud SQL /
// Hostinger MySQL) when DB_HOST is set in .env, otherwise falls back to a local
// SQLite file so the app still runs for development. Mirrors the Node schema.
declare(strict_types=1);
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/marketing.php';   // discount codes and creators

/* ---------------- .env loader ----------------------------------------------
   Two files, read in order:

     .env        committed, deploys with the site, MUST hold no passwords.
     .env.local  server only, git-ignored, never deployed — put secrets here.

   .env.local wins. It exists because .env is tracked: a password written into
   .env is published to the repository, and every git deploy overwrites .env on
   the server anyway. .env.local is untouched by deploys.                     */
function env_read_file(string $file, array $env): array {
  if (!is_file($file)) return $env;
  foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#') continue;
    $eq = strpos($line, '=');
    if ($eq === false) continue;
    $k = trim(substr($line, 0, $eq));
    $v = trim(substr($line, $eq + 1));
    if ((str_starts_with($v, '"') && str_ends_with($v, '"')) ||
        (str_starts_with($v, "'") && str_ends_with($v, "'"))) $v = substr($v, 1, -1);
    if ($v !== '') $env[$k] = $v;      // a blank line never wipes a real value
    elseif (!array_key_exists($k, $env)) $env[$k] = '';
  }
  return $env;
}
function env_all(): array {
  static $env = null;
  if ($env !== null) return $env;
  $env = env_read_file(__DIR__ . '/../.env', []);
  $env = env_read_file(__DIR__ . '/../.env.local', $env);
  // Real environment variables win over both files.
  foreach ($env as $k => $_) { $r = getenv($k); if ($r !== false) $env[$k] = $r; }
  return $env;
}
/** True when a setting's live value is the one written in the committed .env — that is, public on GitHub. */
function env_is_public(string $k): bool {
  $committed = env_read_file(__DIR__ . '/../.env', [])[$k] ?? '';
  return $committed !== '' && (string) env($k, '') === $committed;
}
/** Plain-language security problems the owner should fix, shown in the admin until they are. */
function security_warnings(): array {
  $w = [];
  if (env_is_public('ADMIN_TOKEN'))
    $w[] = 'Your main admin password is written in the public GitHub repository (.env), so anyone can sign in as you. Put a new one in public_html/.env.local as ADMIN_TOKEN=… (DEPLOY.md, first section).';
  elseif (strlen(cfg()['adminToken']) < 12)
    $w[] = 'Your main admin password is short. Use at least 12 characters (ADMIN_TOKEN in public_html/.env.local).';
  if (env_is_public('SMTP_PASS'))
    $w[] = 'The mailbox password is written in the public GitHub repository (.env). Change it in hPanel → Emails, and keep the new one only in public_html/.env.local.';
  if (env('DB_HOST') && env_is_public('DB_PASSWORD'))
    $w[] = 'The database password is written in the public GitHub repository (.env). Change it, and keep the new one only in public_html/.env.local.';
  return $w;
}
function env(string $k, $default = null) {
  $e = env_all();
  if (array_key_exists($k, $e) && $e[$k] !== '') return $e[$k];
  $r = getenv($k);
  return ($r !== false && $r !== '') ? $r : $default;
}

/* ---------------- config ---------------- */
// "Today", busiest hours and email dates follow the shop's own clock.
date_default_timezone_set((string) (env('TIMEZONE', 'Asia/Karachi') ?: 'Asia/Karachi'));

function cfg(): array {
  return [
    'currency'        => env('CURRENCY', 'Rs'),
    'freeDeliveryOver'=> (int) env('FREE_DELIVERY_OVER', '2500'),
    'deliveryFee'     => (int) env('DELIVERY_FEE', '150'),
    // No fallback: a password written in the code is a password anyone can read.
    // Without ADMIN_TOKEN the owner account simply cannot sign in.
    'adminToken'      => (string) env('ADMIN_TOKEN', ''),
    'brandName'       => env('BRAND_NAME', 'Fudgio'),
    'adminDomain'     => env('ADMIN_DOMAIN', 'admin.fudgio.com'),
    'siteUrl'         => env('SITE_URL', 'https://fudgio.com'),
  ];
}

/* ---------------- PDO connection ---------------- */
function db_driver(): string {
  db();
  return $GLOBALS['__fudgio_driver'];
}
function db(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;
  $url = (string) env('DATABASE_URL', '');
  $host = env('DB_HOST');
  if (preg_match('#^postgres(ql)?://#i', $url)) {
    $pdo = db_connect_pgsql($url);
    $GLOBALS['__fudgio_driver'] = 'pgsql';
  } elseif ($host) {
    $port = env('DB_PORT', '3306');
    $name = env('DB_NAME', 'fudgio');
    $user = env('DB_USER', 'root');
    $pass = env('DB_PASSWORD', '');
    $dsn  = "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4";
    $opts = [
      PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::ATTR_TIMEOUT            => 10,
    ];
    if (env('DB_SSL') === 'true') {
      // Cloud SQL public IP requires SSL. We connect over TLS without pinning a
      // CA cert (server-side encryption); set DB_SSL_CA to a CA path to verify.
      $ca = env('DB_SSL_CA');
      if ($ca) $opts[PDO::MYSQL_ATTR_SSL_CA] = $ca;
      if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT'))
        $opts[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
    }
    $pdo = new PDO($dsn, $user, $pass, $opts);
    $GLOBALS['__fudgio_driver'] = 'mysql';
  } else {
    // Store the SQLite file OUTSIDE the web root by default so a git redeploy
    // (which replaces public_html) can't wipe your orders. Override with
    // DB_SQLITE_PATH in .env if you want a specific location.
    $sqlitePath = env('DB_SQLITE_PATH');
    if (!$sqlitePath) {
      $candidates = [dirname(__DIR__, 2) . '/fudgio-data', __DIR__ . '/../data'];
      $dir = null;
      foreach ($candidates as $c) { if (@is_dir($c) || @mkdir($c, 0775, true)) { $dir = $c; break; } }
      $dir = $dir ?: sys_get_temp_dir();
      $sqlitePath = $dir . '/fudgio.sqlite';
    }
    $pdo = new PDO('sqlite:' . $sqlitePath, null, null, [PDO::ATTR_TIMEOUT => 10]);
    $GLOBALS['__fudgio_sqlite'] = $sqlitePath;
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    // Under load many requests write at once (visits, orders). Wait up to 10s
    // for the lock rather than failing with "database is locked", and with the
    // WAL journal (set in db_init) NORMAL sync is safe and much faster.
    $pdo->exec('PRAGMA busy_timeout = 10000');
    $pdo->exec('PRAGMA synchronous = NORMAL');
    $GLOBALS['__fudgio_driver'] = 'sqlite';
  }
  db_init($pdo, $GLOBALS['__fudgio_driver']);
  return $pdo;
}

/**
 * PostgreSQL — e.g. Supabase. DATABASE_URL is the "URI" connection string from
 * Supabase (Connect → Transaction pooler), with your database password in it.
 * The pooler address is the one to use: shared hosting usually has no IPv6,
 * which Supabase's direct address needs. Prepared statements are emulated so
 * the pooler's transaction mode, which cannot keep them, works too.
 */
function db_connect_pgsql(string $url): PDO {
  $u = parse_url($url);
  if (!$u || empty($u['host'])) throw new RuntimeException('DATABASE_URL is not a valid postgresql:// address.');
  parse_str($u['query'] ?? '', $q);
  $name = ltrim($u['path'] ?? '', '/') ?: 'postgres';
  $dsn = 'pgsql:host=' . $u['host'] . ';port=' . ($u['port'] ?? 5432) . ';dbname=' . $name
       . ';sslmode=' . preg_replace('/[^a-z-]/', '', $q['sslmode'] ?? 'require');
  return new PDO($dsn, rawurldecode($u['user'] ?? 'postgres'), rawurldecode($u['pass'] ?? ''), [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_TIMEOUT            => 10,
    PDO::ATTR_EMULATE_PREPARES   => true,
  ]);
}

/* ---------------- schema + seed ----------------
   Creating tables, migrating and adding indexes used to run on every request.
   Under a traffic spike that is a dozen statements, including a write, before
   any real work. Now it runs once per DB_VERSION: a single cheap read tells
   every later request the database is already set up. Bump DB_VERSION whenever
   db_setup() changes what it creates. */
const DB_VERSION = 5;

function db_init(PDO $pdo, string $driver): void {
  if (db_version($pdo) >= DB_VERSION) return;
  // Many requests can arrive together right after a deploy. Only one sets the
  // database up; the rest wait for it briefly, then carry on either way, since
  // every step below is safe to repeat.
  if ($driver === 'sqlite') {
    try { $pdo->exec('PRAGMA journal_mode=WAL'); } catch (Throwable $e) {}
    try { $pdo->exec('BEGIN IMMEDIATE'); } catch (Throwable $e) { return; }
    try {
      if (db_version($pdo) < DB_VERSION) db_setup($pdo, $driver);
      $pdo->exec('COMMIT');
    } catch (Throwable $e) {
      try { $pdo->exec('ROLLBACK'); } catch (Throwable $e2) {}
      error_log('Fudgio: database setup failed: ' . $e->getMessage());
    }
    return;
  }
  if ($driver === 'pgsql') {
    try {
      $pdo->beginTransaction();
      $pdo->query('SELECT pg_advisory_xact_lock(727001)')->fetchAll();   // released at commit
      if (db_version($pdo, $driver) < DB_VERSION) db_setup($pdo, $driver);
      $pdo->commit();
    } catch (Throwable $e) {
      try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable $e2) {}
      error_log('Fudgio: database setup failed: ' . $e->getMessage());
    }
    return;
  }
  $got = false;
  try { $got = (int) $pdo->query("SELECT GET_LOCK('fudgio_db_setup', 25)")->fetchColumn() === 1; } catch (Throwable $e) {}
  try {
    if (db_version($pdo) < DB_VERSION) db_setup($pdo, $driver);
  } catch (Throwable $e) {
    error_log('Fudgio: database setup failed: ' . $e->getMessage());
  } finally {
    if ($got) try { $pdo->query("SELECT RELEASE_LOCK('fudgio_db_setup')")->fetchAll(); } catch (Throwable $e) {}
  }
}
function db_version(PDO $pdo, string $driver = ''): int {
  $driver = $driver ?: ($GLOBALS['__fudgio_driver'] ?? '');
  try {
    // In a PostgreSQL transaction a failed query poisons the rest, so check first.
    if ($driver === 'pgsql' && !$pdo->query("SELECT to_regclass('counters') IS NOT NULL")->fetchColumn()) return 0;
    $st = $pdo->query("SELECT value FROM counters WHERE name='dbVersion'");
    $v = $st->fetchColumn(); $st->closeCursor();
    return (int) $v;
  } catch (Throwable $e) { return 0; }
}

function db_setup(PDO $pdo, string $driver): void {
  $bigimg = $driver === 'mysql' ? 'LONGTEXT' : 'TEXT';
  $pdo->exec("CREATE TABLE IF NOT EXISTS products (
    id VARCHAR(40) PRIMARY KEY, slug VARCHAR(120), name VARCHAR(160), tagline VARCHAR(255),
    description TEXT, price INT, gradient VARCHAR(255), emoji VARCHAR(16), image_url $bigimg,
    flavors TEXT, sizes TEXT, allergens TEXT, contains_nuts INT DEFAULT 0,
    stock INT DEFAULT 0, sold INT DEFAULT 0, featured INT DEFAULT 0, active INT DEFAULT 1,
    sort_order INT DEFAULT 0, created_at BIGINT)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS users (
    id VARCHAR(40) PRIMARY KEY, name VARCHAR(160), email VARCHAR(191), phone VARCHAR(40),
    password_hash VARCHAR(255), google_id VARCHAR(64), avatar_url TEXT,
    city VARCHAR(120), address TEXT, order_count INT DEFAULT 0, total_spent INT DEFAULT 0,
    created_at BIGINT, last_order_at BIGINT, last_login_at BIGINT)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS orders (
    id VARCHAR(40) PRIMARY KEY, user_id VARCHAR(40), items TEXT, customer TEXT,
    subtotal INT, delivery_fee INT, total INT, payment_method VARCHAR(20),
    status VARCHAR(40), status_history TEXT, created_at BIGINT)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS visits (
    id VARCHAR(40) PRIMARY KEY, visitor VARCHAR(40), page VARCHAR(191), ip VARCHAR(64),
    referrer VARCHAR(255), ua VARCHAR(255), created_at BIGINT)");
  // Checkout is gated by an image CAPTCHA rather than an emailed code; the
  // old email_otp table is no longer created. An existing one is left alone
  // rather than dropped, so no live data disappears on deploy.
  $pdo->exec("CREATE TABLE IF NOT EXISTS captcha (
    id VARCHAR(40) PRIMARY KEY, answer_hash VARCHAR(80), expires_at BIGINT,
    attempts INT DEFAULT 0, used INT DEFAULT 0, created_at BIGINT)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS phone_otp (
    phone VARCHAR(24) PRIMARY KEY, code_hash VARCHAR(255), expires_at BIGINT,
    attempts INT DEFAULT 0, sends INT DEFAULT 0, last_sent BIGINT,
    verified_at BIGINT, created_at BIGINT)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS rate_hits (
    id VARCHAR(40) PRIMARY KEY, bucket VARCHAR(80), ip VARCHAR(64), created_at BIGINT)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS settings (k VARCHAR(40) PRIMARY KEY, v TEXT)");
  // One row per shopping visit (30 minutes of inactivity starts a new one):
  // what the admin's live view, time on site, funnel and abandoned carts read.
  $pdo->exec("CREATE TABLE IF NOT EXISTS sessions (
    id VARCHAR(40) PRIMARY KEY, visitor VARCHAR(40), started_at BIGINT, last_seen BIGINT,
    page VARCHAR(191), landing VARCHAR(191), source VARCHAR(80), device VARCHAR(12), pages INT DEFAULT 1,
    cart_items TEXT, cart_value INT DEFAULT 0, cart_at BIGINT, checkout_at BIGINT, order_id VARCHAR(40), ordered_at BIGINT)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS counters (name VARCHAR(40) PRIMARY KEY, value BIGINT)");
  // Discount codes, and the creators (affiliates) who each have one. Named
  // apart from the bandana version's "coupons" table, which an old database
  // may still hold with different columns.
  $pdo->exec("CREATE TABLE IF NOT EXISTS discount_codes (
    id VARCHAR(40) PRIMARY KEY, code VARCHAR(40), kind VARCHAR(12), value INT DEFAULT 0,
    min_subtotal INT DEFAULT 0, max_uses INT DEFAULT 0, uses INT DEFAULT 0, once_per_customer INT DEFAULT 0,
    expires_at BIGINT, active INT DEFAULT 1, note VARCHAR(200), creator_id VARCHAR(40), created_at BIGINT)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS creators (
    id VARCHAR(40) PRIMARY KEY, name VARCHAR(120), email VARCHAR(191), phone VARCHAR(40), handle VARCHAR(255),
    audience VARCHAR(60), pitch TEXT, code VARCHAR(40), discount_pct INT DEFAULT 5, commission_pct INT DEFAULT 10,
    status VARCHAR(12), password_hash VARCHAR(255), payout_method VARCHAR(30), payout_details VARCHAR(255),
    terms_version INT DEFAULT 1, terms_seen INT DEFAULT 1, terms_note TEXT, clicks INT DEFAULT 0,
    reset_hash VARCHAR(64), reset_expires BIGINT, created_at BIGINT, last_login_at BIGINT)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS creator_payouts (
    id VARCHAR(40) PRIMARY KEY, creator_id VARCHAR(40), amount INT, note VARCHAR(200), created_at BIGINT)");
  // Messages sent from the contact page (also emailed to the owner).
  $pdo->exec("CREATE TABLE IF NOT EXISTS messages (
    id VARCHAR(40) PRIMARY KEY, name VARCHAR(120), email VARCHAR(191), phone VARCHAR(40), topic VARCHAR(40),
    body TEXT, handled INT DEFAULT 0, created_at BIGINT)");
  // Admin staff accounts and their sign-ins (see "admin accounts" below).
  $pdo->exec("CREATE TABLE IF NOT EXISTS admin_users (
    id VARCHAR(40) PRIMARY KEY, name VARCHAR(80), password_hash VARCHAR(255), perms TEXT,
    active INT DEFAULT 1, created_at BIGINT, last_login_at BIGINT)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS admin_sessions (
    id VARCHAR(64) PRIMARY KEY, user_id VARCHAR(40), fp VARCHAR(64), created_at BIGINT, expires_at BIGINT)");
  $pdo->exec(['mysql' => "INSERT IGNORE INTO counters (name, value) VALUES ('orderSeq', 1000)",
              'pgsql' => "INSERT INTO counters (name, value) VALUES ('orderSeq', 1000) ON CONFLICT (name) DO NOTHING",
             ][$driver] ?? "INSERT OR IGNORE INTO counters (name, value) VALUES ('orderSeq', 1000)");

  // Columns added since the first version.
  db_add_column($pdo, 'orders', 'client_key', 'VARCHAR(64)', $driver);   // makes a retried checkout safe
  db_add_column($pdo, 'products', 'image_ver', 'VARCHAR(16)', $driver);   // cache-busts a product photo URL
  db_add_column($pdo, 'orders', 'coupon_code', 'VARCHAR(40)', $driver);   // the discount code used, if any
  db_add_column($pdo, 'orders', 'discount', 'INT DEFAULT 0', $driver);    // rupees taken off by it
  db_add_column($pdo, 'orders', 'creator_id', 'VARCHAR(40)', $driver);    // the creator whose code it was
  db_add_column($pdo, 'orders', 'commission', 'INT DEFAULT 0', $driver);  // what that creator earns on it

  // Every lookup the shop makes under load has an index, so none of them
  // reads a whole table that grows with traffic.
  db_index($pdo, 'idx_rate_bucket', 'rate_hits', 'bucket, created_at', false, $driver);
  db_index($pdo, 'idx_rate_time', 'rate_hits', 'created_at', false, $driver);
  db_index($pdo, 'idx_visits_time', 'visits', 'created_at', false, $driver);
  db_index($pdo, 'idx_visits_ip', 'visits', 'ip, created_at', false, $driver);
  db_index($pdo, 'idx_visits_visitor', 'visits', 'visitor', false, $driver);
  db_index($pdo, 'idx_orders_time', 'orders', 'created_at', false, $driver);
  db_index($pdo, 'idx_orders_user', 'orders', 'user_id', false, $driver);
  db_index($pdo, 'uq_orders_client_key', 'orders', 'client_key', true, $driver);
  db_index($pdo, 'idx_users_phone', 'users', 'phone', false, $driver);
  db_index($pdo, 'idx_users_email', 'users', 'email', false, $driver);
  db_index($pdo, 'idx_captcha_expiry', 'captcha', 'expires_at', false, $driver);
  db_index($pdo, 'idx_admin_sessions_user', 'admin_sessions', 'user_id', false, $driver);
  db_index($pdo, 'idx_sessions_seen', 'sessions', 'last_seen', false, $driver);
  db_index($pdo, 'idx_sessions_start', 'sessions', 'started_at', false, $driver);
  db_index($pdo, 'uq_discount_codes_code', 'discount_codes', 'code', true, $driver);
  db_index($pdo, 'uq_creators_email', 'creators', 'email', true, $driver);
  db_index($pdo, 'idx_orders_creator', 'orders', 'creator_id', false, $driver);
  db_index($pdo, 'idx_orders_coupon', 'orders', 'coupon_code', false, $driver);
  db_index($pdo, 'idx_payouts_creator', 'creator_payouts', 'creator_id', false, $driver);
  db_index($pdo, 'idx_messages_time', 'messages', 'created_at', false, $driver);

  $count = (int) $pdo->query("SELECT COUNT(*) AS c FROM products")->fetch()['c'];
  if ($count === 0) db_seed($pdo);

  db_undo_bandanas($pdo, $driver);
  db_migrate($pdo);

  // Photos stored before image_ver existed get one now.
  $up = $pdo->prepare("UPDATE products SET image_ver=? WHERE id=?");
  foreach ($pdo->query("SELECT id, image_url FROM products WHERE image_ver IS NULL AND image_url IS NOT NULL")->fetchAll() as $r)
    $up->execute([image_version($r['image_url']), $r['id']]);

  db_upsert('counters', 'name', 'value', 'dbVersion', DB_VERSION, $pdo, $driver);
}
/** Whether a table has a column, asked without a failing query (which would abort a PostgreSQL transaction). */
function db_has_column(PDO $pdo, string $table, string $col, string $driver): bool {
  if ($driver === 'sqlite') {
    foreach ($pdo->query("PRAGMA table_info($table)")->fetchAll() as $c) if ($c['name'] === $col) return true;
    return false;
  }
  $schema = $driver === 'mysql' ? 'DATABASE()' : 'current_schema()';
  $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = $schema AND table_name = ? AND column_name = ?");
  $st->execute([$table, $col]);
  return (int) $st->fetchColumn() > 0;
}
function db_add_column(PDO $pdo, string $table, string $col, string $type, string $driver = ''): void {
  $driver = $driver ?: db_driver();
  if (!db_has_column($pdo, $table, $col, $driver)) $pdo->exec("ALTER TABLE $table ADD COLUMN $col $type");
}
function db_index(PDO $pdo, string $name, string $table, string $cols, bool $unique = false, string $driver = ''): void {
  $kind = 'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX ';
  // MySQL has no CREATE INDEX IF NOT EXISTS; an index that is already there just fails.
  if (($driver ?: ($GLOBALS['__fudgio_driver'] ?? '')) === 'mysql') { try { $pdo->exec("$kind$name ON $table ($cols)"); } catch (Throwable $e) {} return; }
  $pdo->exec("{$kind}IF NOT EXISTS $name ON $table ($cols)");
}
/** Insert a key/value row, or update it if the key is already there — in each database's own words. */
function db_upsert(string $table, string $keyCol, string $valCol, $key, $val, ?PDO $pdo = null, string $driver = ''): void {
  $pdo = $pdo ?: db(); $driver = $driver ?: db_driver();
  if ($driver === 'mysql') $pdo->prepare("INSERT INTO $table ($keyCol, $valCol) VALUES (?, ?) ON DUPLICATE KEY UPDATE $valCol = ?")->execute([$key, $val, $val]);
  elseif ($driver === 'pgsql') $pdo->prepare("INSERT INTO $table ($keyCol, $valCol) VALUES (?, ?) ON CONFLICT ($keyCol) DO UPDATE SET $valCol = EXCLUDED.$valCol")->execute([$key, $val]);
  else $pdo->prepare("INSERT OR REPLACE INTO $table ($keyCol, $valCol) VALUES (?, ?)")->execute([$key, $val]);
}
/** A short fingerprint of a stored photo, used to version its URL. */
function image_version($img): ?string { return is_string($img) && $img !== '' ? substr(sha1($img), 0, 12) : null; }

/**
 * Runs $fn as one transaction: all of it is saved, or none of it. SQLite takes
 * the write lock up front (BEGIN IMMEDIATE) so two orders queue for it rather
 * than both reading first and then one failing with "database is locked".
 */
function db_tx(callable $fn) {
  $pdo = db(); $sqlite = db_driver() === 'sqlite';
  if ($sqlite) $pdo->exec('BEGIN IMMEDIATE'); else $pdo->beginTransaction();
  try {
    $r = $fn();
    if ($sqlite) $pdo->exec('COMMIT'); else $pdo->commit();
    return $r;
  } catch (Throwable $e) {
    try { if ($sqlite) $pdo->exec('ROLLBACK'); else $pdo->rollBack(); } catch (Throwable $e2) {}
    throw $e;
  }
}

/**
 * For a while this shop sold bandanas, and that version hid the brownies and
 * added its own products to this same database. This puts the brownies back
 * on the shop and takes the bandanas off — once: a counter row records that
 * it ran, so whatever the admin changes afterwards stays as they left it.
 * Nothing is deleted. The bandana rows stay, hidden, and orders are untouched.
 */
function db_undo_bandanas(PDO $pdo, string $driver = ''): void {
  try {
    // Only a database the bandana version ran on has print colours.
    if (!db_has_column($pdo, 'products', 'color', $driver ?: db_driver())) return;
    if ($pdo->query("SELECT value FROM counters WHERE name='bandanasUndone'")->fetch()) return;

    $pdo->exec("UPDATE products SET active=0, featured=0 WHERE color IS NOT NULL AND color<>''");
    $pdo->exec("UPDATE products SET active=1, featured=1 WHERE slug IN ('chocolate','nutty-delight','salted-caramel')");
    // A brownie deleted while it was hidden comes back from the seed.
    db_seed($pdo, array_column($pdo->query("SELECT slug FROM products")->fetchAll(), 'slug'));

    $pdo->exec("INSERT INTO counters (name, value) VALUES ('bandanasUndone', 1)");
  } catch (Throwable $e) {
    error_log('Fudgio: restoring the brownies failed: ' . $e->getMessage());
  }
}

/**
 * Brings existing rows up to date with the current catalogue shape. Runs on
 * every request, so it must be cheap and must converge: once a row matches,
 * no UPDATE is issued and the whole thing is three SELECTed rows.
 *
 * Prices the admin has set are never overwritten — the migration only drops
 * sizes we no longer sell and fills in ones that are missing.
 */
function db_migrate(PDO $pdo): void {
  // Every brownie is sold exactly three ways, in this order.
  $WANT = [
    ['key' => 'single', 'label' => 'Single brownie', 'pieces' => 1],
    ['key' => '6',      'label' => 'Box of 6',       'pieces' => 6],
    ['key' => '9',      'label' => 'Box of 9',       'pieces' => 9],
  ];
  // Ratios taken from the seed prices, used only to invent a price for a size
  // that does not exist yet. Anything already priced keeps its price.
  $FROM_SIX = ['single' => 0.211, '6' => 1.0, '9' => 1.433];

  /** Which of the three a stored label refers to, or null if we no longer sell it. */
  $classify = function (string $label): ?string {
    $l = strtolower($label);
    if (strpos($l, 'single') !== false || strpos($l, '1 ') === 0) return 'single';
    if (strpos($l, '6') !== false) return '6';
    if (strpos($l, '9') !== false) return '9';
    return null;
  };

  // The palette moved from browns to the brand's black/orange/pink. Only the
  // known old values are replaced, so a gradient set in the admin survives.
  $GRADIENTS = [
    'chocolate'      => 'linear-gradient(135deg,#0b0a0a,#ff6a13)',
    'nutty-delight'  => 'linear-gradient(135deg,#ff6a13,#ff2e88)',
    'salted-caramel' => 'linear-gradient(135deg,#ff2e88,#0b0a0a)',
  ];
  $OLD_GRADIENTS = [
    'linear-gradient(135deg,#5b3a29,#2b1a12)', 'linear-gradient(135deg, #5b3a29 0%, #2b1a12 100%)',
    'linear-gradient(135deg,#6d4c2f,#3a2417)', 'linear-gradient(135deg, #6d4c2f 0%, #3a2417 100%)',
    'linear-gradient(135deg,#a06a34,#3b230f)', 'linear-gradient(135deg, #a06a34 0%, #3b230f 100%)',
  ];

  try {
    // Hidden rows are left alone, so the bandanas keep their own prices.
    $rows = $pdo->query("SELECT id, slug, sizes, price, gradient FROM products WHERE active=1")->fetchAll();
    $updSizes = $pdo->prepare("UPDATE products SET sizes=? WHERE id=?");
    $updGrad  = $pdo->prepare("UPDATE products SET gradient=? WHERE id=?");

    foreach ($rows as $r) {
      /* ---- sizes: exactly the three we sell ---- */
      $current = json_decode($r['sizes'] ?? '[]', true) ?: [];
      $priced  = [];
      foreach ($current as $s) {
        $key = $classify((string)($s['label'] ?? ''));
        if ($key !== null && !isset($priced[$key])) $priced[$key] = (int)($s['price'] ?? 0);
      }

      // Work out a per-box-of-6 baseline to derive anything still missing.
      $six = $priced['6']
          ?? (isset($priced['single']) ? (int) round($priced['single'] / $FROM_SIX['single'])
          :  (isset($priced['9'])      ? (int) round($priced['9']      / $FROM_SIX['9'])
          :  max(1, (int)($r['price'] ?? 900))));

      $next = [];
      foreach ($WANT as $w) {
        $price = $priced[$w['key']] ?? (int) (round($six * $FROM_SIX[$w['key']] / 10) * 10);
        $next[] = ['label' => $w['label'], 'pieces' => $w['pieces'], 'price' => max(1, $price)];
      }
      // Only write when something actually changed, so this settles to a no-op.
      if (json_encode($next) !== json_encode($current)) $updSizes->execute([json_encode($next), $r['id']]);

      /* ---- gradient: retire the old brown pairs ---- */
      $grad = trim((string)($r['gradient'] ?? ''));
      if (isset($GRADIENTS[$r['slug']]) && ($grad === '' || in_array($grad, $OLD_GRADIENTS, true))) {
        $updGrad->execute([$GRADIENTS[$r['slug']], $r['id']]);
      }
    }
  } catch (Throwable $e) { /* non-fatal: never block a page load on a migration */ }
}

/** Adds the three brownies, skipping any slug in $skip. */
function db_seed(PDO $pdo, array $skip = []): void {
  $now = now_ms();
  $catalog = [
    ['chocolate', 'Classic Chocolate', 'The original, impossibly fudgy',
     'Dense, gooey and deeply chocolatey with a crackly, paper-thin top. Made from our secret small-batch recipe using premium dark chocolate and real butter.',
     900, 'linear-gradient(135deg,#0b0a0a,#ff6a13)', '🍫',
     [['label'=>'Single brownie','pieces'=>1,'price'=>190],['label'=>'Box of 6','pieces'=>6,'price'=>900],['label'=>'Box of 9','pieces'=>9,'price'=>1290]],
     ['Gluten (wheat)','Dairy','Eggs','Soy'], 0, 60, 0],
    ['nutty-delight', 'Nutty Delight', 'Loaded with toasted nuts',
     'A rich chocolate brownie packed with roasted walnuts and hazelnuts for a satisfying crunch in every bite. Made from our secret small-batch recipe.',
     1050, 'linear-gradient(135deg,#ff6a13,#ff2e88)', '🌰',
     [['label'=>'Single brownie','pieces'=>1,'price'=>220],['label'=>'Box of 6','pieces'=>6,'price'=>1050],['label'=>'Box of 9','pieces'=>9,'price'=>1490]],
     ['Tree nuts (walnut, hazelnut)','Gluten (wheat)','Dairy','Eggs','Soy'], 1, 45, 1],
    ['salted-caramel', 'Salted Caramel', 'Sweet, salty, unforgettable',
     'Ribbons of golden salted caramel swirled through a fudgy chocolate brownie and finished with a pinch of flaky sea salt. Made from our secret small-batch recipe.',
     1050, 'linear-gradient(135deg,#ff2e88,#0b0a0a)', '🍯',
     [['label'=>'Single brownie','pieces'=>1,'price'=>220],['label'=>'Box of 6','pieces'=>6,'price'=>1050],['label'=>'Box of 9','pieces'=>9,'price'=>1490]],
     ['Gluten (wheat)','Dairy','Eggs','Soy'], 0, 50, 2],
  ];
  $st = $pdo->prepare("INSERT INTO products
    (id, slug, name, tagline, description, price, gradient, emoji, image_url,
     flavors, sizes, allergens, contains_nuts, stock, sold, featured, active, sort_order, created_at)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
  foreach ($catalog as $c) {
    [$slug,$name,$tag,$desc,$price,$grad,$emoji,$sizes,$allergens,$nuts,$stock,$sort] = $c;
    if (in_array($slug, $skip, true)) continue;
    $st->execute([gen_id(), $slug, $name, $tag, $desc, $price, $grad, $emoji, null,
      json_encode([$name]), json_encode($sizes), json_encode($allergens), $nuts,
      $stock, 0, 1, 1, $sort, $now]);
  }
}

/* ---------------- helpers ---------------- */
function now_ms(): int { return (int) round(microtime(true) * 1000); }
function gen_id(): string { return base_convert((string) time(), 10, 36) . bin2hex(random_bytes(4)); }
function jdec($s, $d = []) { if ($s === null || $s === '') return $d; $v = json_decode($s, true); return $v === null ? $d : $v; }

function map_product(array $r): array {
  return [
    'id'=>$r['id'],'slug'=>$r['slug'],'name'=>$r['name'],'tagline'=>$r['tagline'],
    'description'=>$r['description'],'price'=>(int)$r['price'],'gradient'=>$r['gradient'],
    'emoji'=>$r['emoji'],'imageUrl'=>$r['image_url'],'flavors'=>jdec($r['flavors']),
    'sizes'=>jdec($r['sizes']),'allergens'=>jdec($r['allergens']),
    'containsNuts'=>(bool)$r['contains_nuts'],'stock'=>(int)$r['stock'],'sold'=>(int)$r['sold'],
    'featured'=>(bool)$r['featured'],'active'=>(bool)$r['active'],'sort'=>(int)$r['sort_order'],
    'createdAt'=>(int)$r['created_at'],
  ];
}
function map_order(array $r): array {
  return [
    'id'=>$r['id'],'userId'=>$r['user_id'],'items'=>jdec($r['items']),'customer'=>jdec($r['customer'], (object)[]),
    'subtotal'=>(int)$r['subtotal'],'deliveryFee'=>(int)$r['delivery_fee'],'total'=>(int)$r['total'],
    'paymentMethod'=>$r['payment_method'],'status'=>$r['status'],'statusHistory'=>jdec($r['status_history']),
    'createdAt'=>(int)$r['created_at'],
    'couponCode'=>$r['coupon_code'] ?? null, 'discount'=>(int)($r['discount'] ?? 0),
    'creatorId'=>$r['creator_id'] ?? null, 'commission'=>(int)($r['commission'] ?? 0),
  ];
}
function map_user(array $r): array {
  return [
    'id'=>$r['id'],'name'=>$r['name'],'email'=>$r['email'],'phone'=>$r['phone'],
    'avatarUrl'=>$r['avatar_url'],'city'=>$r['city'],'address'=>$r['address'],
    'orders'=>(int)$r['order_count'],'totalSpent'=>(int)$r['total_spent'],
    'createdAt'=>(int)$r['created_at'],
    'lastOrderAt'=>$r['last_order_at']!==null?(int)$r['last_order_at']:null,
  ];
}

/* ---------------- products ---------------- */
function products_all(bool $includeInactive = false): array {
  $sql = "SELECT * FROM products " . ($includeInactive ? '' : 'WHERE active=1') . " ORDER BY featured DESC, sort_order ASC";
  return array_map('map_product', db()->query($sql)->fetchAll());
}
function product_get(string $idOrSlug, bool $includeInactive = false): ?array {
  $st = db()->prepare("SELECT * FROM products WHERE (id=? OR slug=?) " . ($includeInactive ? '' : 'AND active=1') . " LIMIT 1");
  $st->execute([$idOrSlug, $idOrSlug]);
  $r = $st->fetch();
  return $r ? map_product($r) : null;
}
function product_update(string $id, array $patch): ?array {
  $cur = product_get($id, true);
  if (!$cur) return null;
  $m = array_merge($cur, $patch);
  $st = db()->prepare("UPDATE products SET slug=?, name=?, tagline=?, description=?, price=?, gradient=?, emoji=?,
    image_url=?, image_ver=?, flavors=?, sizes=?, allergens=?, contains_nuts=?, stock=?, sold=?, featured=?, active=?, sort_order=? WHERE id=?");
  $st->execute([$m['slug'],$m['name'],$m['tagline'],$m['description'],(int)$m['price'],$m['gradient'],$m['emoji'],
    $m['imageUrl'] ?? null, image_version($m['imageUrl'] ?? null), json_encode($m['flavors']), json_encode($m['sizes']), json_encode($m['allergens']),
    !empty($m['containsNuts'])?1:0, (int)$m['stock'], (int)$m['sold'], !empty($m['featured'])?1:0,
    !empty($m['active'])?1:0, (int)($m['sort'] ?? 0), $id]);
  db_migrate(db());        // sizes follow the shop's rules after any edit
  resp_cache_clear();
  return product_get($id, true);
}
function product_create(array $d): array {
  $id = gen_id();
  $slug = $d['slug'] ?? strtolower(preg_replace('/[^a-z0-9]+/i', '-', trim($d['name'] ?? 'brownie')));
  $slug = trim($slug, '-') ?: 'brownie';
  $st = db()->prepare("INSERT INTO products
    (id, slug, name, tagline, description, price, gradient, emoji, image_url, image_ver,
     flavors, sizes, allergens, contains_nuts, stock, sold, featured, active, sort_order, created_at)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
  $st->execute([$id, $slug, $d['name'] ?? 'New Brownie', $d['tagline'] ?? '', $d['description'] ?? '',
    (int)($d['price'] ?? 0), $d['gradient'] ?? 'linear-gradient(135deg,#5b3a29,#2b1a12)', $d['emoji'] ?? '🍫',
    $d['imageUrl'] ?? null, image_version($d['imageUrl'] ?? null), json_encode($d['flavors'] ?? []), json_encode($d['sizes'] ?? []),
    json_encode($d['allergens'] ?? []), !empty($d['containsNuts'])?1:0, (int)($d['stock'] ?? 0), 0,
    !empty($d['featured'])?1:0, isset($d['active']) ? ((int)!!$d['active']) : 1, (int)($d['sort'] ?? 0), now_ms()]);
  db_migrate(db());
  resp_cache_clear();
  return product_get($id, true);
}

/* ---------------- orders ---------------- */
/**
 * Removes a product from the catalogue for good.
 *
 * Safe with respect to order history: order_create() snapshots the name,
 * price, size and image of every line into the order itself, so past orders
 * still render correctly once the product row is gone.
 */
function product_delete(string $id): bool {
  $st = db()->prepare("DELETE FROM products WHERE id=?");
  $st->execute([$id]);
  resp_cache_clear();
  return $st->rowCount() > 0;
}
/**
 * Puts stock back (a cancelled or deleted order) in one statement, so it can
 * never overwrite a sale that happened at the same moment.
 */
function product_restock(string $id, int $qty): void {
  db()->prepare("UPDATE products SET stock = stock + ?, sold = CASE WHEN sold > ? THEN sold - ? ELSE 0 END WHERE id = ?")
    ->execute([$qty, $qty, $qty, $id]);
  resp_cache_clear();
}

/**
 * The catalogue as the storefront sees it: active products only, and a photo
 * as a URL the browser can cache instead of a data URI inside every response.
 * The photos themselves are not even read here.
 */
function products_public(): array {
  $rows = db()->query("SELECT id, slug, name, tagline, description, price, gradient, emoji, flavors, sizes,
      allergens, contains_nuts, stock, sold, featured, active, sort_order, created_at, image_ver,
      CASE WHEN image_url LIKE 'data:%' THEN NULL ELSE image_url END AS image_url,
      CASE WHEN image_url LIKE 'data:%' THEN 1 ELSE 0 END AS has_photo
    FROM products WHERE active=1 ORDER BY featured DESC, sort_order ASC")->fetchAll();
  return array_map('product_public_row', $rows);
}
function product_public_row(array $r): array {
  $p = map_product($r + ['image_url' => null]);
  if (!empty($r['has_photo'])) $p['imageUrl'] = product_photo_url($p['id'], $r['image_ver'] ?? null);
  return $p;
}
function product_photo_url(string $id, ?string $ver): string {
  return '/api/products/' . rawurlencode($id) . '/image' . ($ver ? '?v=' . $ver : '');
}
/** One product for the storefront, shaped like products_public(). */
function product_public(array $p): array {
  if (is_string($p['imageUrl'] ?? null) && str_starts_with($p['imageUrl'], 'data:'))
    $p['imageUrl'] = product_photo_url($p['id'], image_version($p['imageUrl']));
  return $p;
}
/** [mime, bytes] of a product's stored photo, or null. */
function product_photo(string $id): ?array {
  $st = db()->prepare("SELECT image_url FROM products WHERE id=? LIMIT 1");
  $st->execute([$id]);
  $img = $st->fetchColumn();
  if (!is_string($img) || !preg_match('#^data:(image/(?:png|jpe?g|webp|gif));base64,(.*)$#s', $img, $m)) return null;
  $bytes = base64_decode(preg_replace('/\s+/', '', $m[2]), true);
  return $bytes === false ? null : [$m[1] === 'image/jpg' ? 'image/jpeg' : $m[1], $bytes];
}

/* ---------------- short response cache ----------------
   Every storefront page asks for the products and the store settings. Under a
   spike that is thousands of identical answers a minute, so each is kept in a
   file for a few seconds and served without touching the database. Anything
   that changes what it would say clears it. */
function resp_cache_dir(): string {
  static $dir = null;
  if ($dir !== null) return $dir;
  // Keyed by the code's folder and the database it reads, so two copies of the
  // site on one account (a staging copy, say) never serve each other's answers.
  $dbId = (string) (env('DATABASE_URL') ?: (env('DB_HOST') ? env('DB_HOST') . '/' . env('DB_NAME') : (env('DB_SQLITE_PATH') ?: 'sqlite')));
  $d = env('CACHE_DIR') ?: sys_get_temp_dir() . '/fudgio-cache-' . substr(sha1(__DIR__ . '|' . $dbId), 0, 10);
  if (!is_dir($d)) @mkdir($d, 0700, true);
  return $dir = (is_dir($d) && is_writable($d)) ? $d : '';
}
function resp_cache_get(string $key, int $ttl): ?string {
  $d = resp_cache_dir(); if ($d === '') return null;
  $t = @filemtime("$d/$key.json");
  if ($t === false || time() - $t >= $ttl) return null;
  $body = @file_get_contents("$d/$key.json");
  return ($body === false || $body === '') ? null : $body;
}
function resp_cache_put(string $key, string $body): void {
  $d = resp_cache_dir(); if ($d === '') return;
  // Write then rename, so a reader never sees a half-written file.
  $tmp = "$d/$key." . getmypid() . '.tmp';
  if (@file_put_contents($tmp, $body) !== false) @rename($tmp, "$d/$key.json");
}
function resp_cache_clear(): void {
  $d = resp_cache_dir(); if ($d === '') return;
  foreach ((array) @glob("$d/*.json") as $f) @unlink($f);
}

/** The next order number. Call inside db_tx(), which makes the bump-and-read atomic. */
function next_order_id(): string {
  db()->exec("UPDATE counters SET value = value + 1 WHERE name='orderSeq'");
  $v = db()->query("SELECT value FROM counters WHERE name='orderSeq'")->fetch()['value'];
  return 'FUD-' . $v;
}
class SoldOut extends RuntimeException {}
class CodeUsedUp extends RuntimeException {}
// Strip markup and control characters from anything a customer types, and cap
// its length. Output is still escaped when rendered — this is defence in depth.
function clean_text($s, int $max = 200): string {
  $s = is_string($s) ? $s : '';
  $s = strip_tags($s);
  $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
  return trim(mb_substr($s, 0, $max));
}

/** The order a checkout attempt already created, if this key was used before. */
function order_by_client_key(string $key): ?array {
  if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $key)) return null;
  $st = db()->prepare("SELECT * FROM orders WHERE client_key=? LIMIT 1");
  $st->execute([$key]);
  $r = $st->fetch();
  return $r ? map_order($r) : null;
}

/**
 * $clientKey is a random id the checkout page keeps until an order succeeds.
 * If the shopper's connection drops after the order was saved and they press
 * the button again, the same key returns the same order (with 'repeat' set)
 * instead of a second order or a confusing "try again later".
 */
function order_create(array $items, array $customer, ?string $userId, string $clientKey = '', string $couponCode = ''): array {
  if ($clientKey !== '' && ($prev = order_by_client_key($clientKey))) return ['order' => $prev, 'repeat' => true];
  if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $clientKey)) $clientKey = '';

  foreach (['name'=>80,'phone'=>30,'email'=>191,'address'=>300,'city'=>60,'notes'=>300] as $f=>$max)
    if (isset($customer[$f])) $customer[$f] = clean_text($customer[$f], $max);

  if (!$items) return ['error' => 'Your cart is empty.'];
  foreach (['name','phone','email','address','city'] as $f)
    if (empty($customer[$f])) return ['error' => 'Please provide your name, phone, email, address and city.'];
  if (!filter_var($customer['email'], FILTER_VALIDATE_EMAIL))
    return ['error' => 'Please enter a valid email address.'];
  $digits = preg_replace('/\D/', '', $customer['phone']);
  if (strlen($digits) < 10 || strlen($digits) > 15)
    return ['error' => 'Please enter a valid phone number.'];
  // We currently deliver in Lahore only.
  $allowedCity = env('DELIVERY_CITY', 'Lahore');
  if (strcasecmp(trim($customer['city']), $allowedCity) !== 0)
    return ['error' => "Sorry, we currently deliver in $allowedCity only."];

  $email = strtolower(trim($customer['email']));

  // Note: the email is a contact address, not a proof of identity — checkout
  // is gated by the CAPTCHA in api/index.php instead of an emailed code. The
  // per-email, per-phone and per-IP limits below are what stop bulk ordering.

  // --- Silent abuse controls (deliberately not advertised on the site) ---
  $now = now_ms();
  $hour = 3600000;

  // One order per email address per hour.
  try {
    $st = db()->prepare("SELECT COUNT(*) c FROM orders WHERE created_at > ? AND LOWER(customer) LIKE ?");
    $st->execute([$now - $hour, '%"email":"' . str_replace('%','\\%',$email) . '"%']);
    $seen = (int)$st->fetch()['c']; $st->closeCursor();   // an open read would block the write below
    if ($seen > 0) return ['error' => 'We could not place this order right now. Please try again later.'];
  } catch (Throwable $e) {}

  // One order per phone number per hour (stops trivially swapping the email).
  try {
    $st = db()->prepare("SELECT COUNT(*) c FROM orders WHERE created_at > ? AND customer LIKE ?");
    $st->execute([$now - $hour, '%"phone":"' . str_replace('%','\\%',trim($customer['phone'])) . '"%']);
    $seen = (int)$st->fetch()['c']; $st->closeCursor();   // an open read would block the write below
    if ($seen > 0) return ['error' => 'We could not place this order right now. Please try again later.'];
  } catch (Throwable $e) {}

  // Per-IP cap so one machine cannot place many orders with different details.
  // Only *placed* orders count (the hit is recorded at the end of this function),
  // otherwise a customer who mistypes their address a few times would lock
  // themselves out. The limit is generous because mobile carriers here put a lot
  // of real customers behind the same IP.
  $ip = function_exists('client_ip') ? client_ip() : ($_SERVER['REMOTE_ADDR'] ?? '');
  if ($ip !== '' && rate_count('order:' . $ip, $hour) >= (int) env('MAX_ORDERS_PER_IP', '8'))
    return ['error' => 'We could not place this order right now. Please try again later.'];

  // Bulk-order guards: cap per-line quantity, total units and order value.
  $maxPerLine  = (int) env('MAX_QTY_PER_ITEM', '20');
  $maxUnits    = (int) env('MAX_UNITS_PER_ORDER', '30');
  $maxValue    = (int) env('MAX_ORDER_VALUE', '50000');
  $totalUnits  = 0;
  if (count($items) > 30) return ['error' => 'That is too many different items for one online order.'];
  foreach ($items as $it) {
    // Quantities must be whole numbers of at least 1. Anything else (0, a
    // negative, a decimal, a string) is a broken or tampered request, not a
    // number to silently round up.
    $raw = $it['qty'] ?? 1;
    if (!is_int($raw) && !(is_string($raw) && ctype_digit($raw)) && !(is_float($raw) && floor($raw) == $raw))
      return ['error' => 'Please choose a valid quantity.'];
    $q = (int) $raw;
    if ($q < 1) return ['error' => 'Please choose a valid quantity.'];
    if ($q > $maxPerLine) return ['error' => "For large orders please contact us directly — maximum $maxPerLine per item online."];
    $totalUnits += $q;
  }
  if ($totalUnits > $maxUnits)
    return ['error' => "For bulk orders please contact us directly — maximum $maxUnits items per online order."];

  $lineItems = []; $subtotal = 0;
  foreach ($items as $it) {
    $p = product_get($it['productId'] ?? '');
    if (!$p) return ['error' => 'A product in your cart is no longer available.'];
    $qty = max(1, (int)($it['qty'] ?? 1));
    if ($p['stock'] < $qty) return ['error' => "Only {$p['stock']} left of {$p['name']}."];
    $unit = $p['price']; $sizeLabel = '';
    if ($p['sizes']) {
      $size = null;
      foreach ($p['sizes'] as $s) if (($s['label'] ?? '') === ($it['size'] ?? '')) $size = $s;
      if (!$size) $size = $p['sizes'][0];
      $unit = (int)$size['price']; $sizeLabel = $size['label'];
    }
    $lineTotal = $unit * $qty; $subtotal += $lineTotal;
    $lineItems[] = ['productId'=>$p['id'],'name'=>$p['name'],'emoji'=>$p['emoji'],
      'size'=>$sizeLabel,'qty'=>$qty,'price'=>$unit,'lineTotal'=>$lineTotal];
  }
  // Everything that can reject the order must run BEFORE stock is committed,
  // otherwise a rejected order would silently eat inventory.
  $s = settings_get();
  if (empty($s['storeOpen'])) return ['error' => 'Sorry, we are currently not accepting orders. Please check back soon.'];
  if ($subtotal > $maxValue)
    return ['error' => 'For large orders please contact us directly so we can arrange it properly.'];

  // A discount code is checked here, on the server, against the real basket —
  // whatever the browser showed is only a preview.
  $code = null; $discount = 0; $freeShip = false;
  if (trim($couponCode) !== '') {
    $v = discount_validate($couponCode, $subtotal, (string)($customer['phone'] ?? ''), (string)($customer['email'] ?? ''));
    if (isset($v['error'])) return ['error' => $v['error'], 'field' => 'coupon'];
    $code = $v['row']; $discount = $v['discount']; $freeShip = $v['freeShip'];
  }
  $delivery = ($freeShip || $subtotal >= $s['freeDeliveryOver']) ? 0 : $s['deliveryFee'];
  // A creator earns their share of what the customer paid for the brownies.
  $creator = ($code && $code['creator_id']) ? creator_row((string)$code['creator_id']) : null;
  $commission = $creator ? (int) round(($subtotal - $discount) * (int)$creator['commission_pct'] / 100) : 0;
  $now = now_ms();
  $order = [
    'id'=>'','userId'=>$userId,'items'=>$lineItems,
    'customer'=>[
      'name'=>trim($customer['name']),'phone'=>trim($customer['phone']),
      'address'=>trim($customer['address']),'city'=>trim($customer['city']),
      'notes'=>trim($customer['notes'] ?? ''),'email'=>trim($customer['email'] ?? ''),
    ],
    'subtotal'=>$subtotal,'deliveryFee'=>$delivery,'total'=>$subtotal-$discount+$delivery,
    'couponCode'=>$code ? $code['code'] : null,'discount'=>$discount,
    'creatorId'=>$creator ? $creator['id'] : null,'commission'=>$commission,
    'paymentMethod'=>'COD','status'=>'Pending','statusHistory'=>[['status'=>'Pending','at'=>$now]],
    'createdAt'=>$now,
  ];
  // Save everything as one transaction: the stock, the order number, the
  // order and the customer record go in together or not at all. Stock is taken
  // only where enough is left, in the same statement that checks it, so two
  // people buying the last box at the same moment cannot both get it.
  try {
    $order = db_tx(function () use ($order, $lineItems, $userId, $clientKey, $now, $code) {
      // A limited code is spent in the same transaction, so two people cannot
      // both use its last use.
      if ($code) {
        $use = db()->prepare("UPDATE discount_codes SET uses = uses + 1 WHERE id = ? AND active = 1 AND (max_uses = 0 OR uses < max_uses)");
        $use->execute([$code['id']]);
        if ($use->rowCount() !== 1) throw new CodeUsedUp();
      }
      $take = db()->prepare("UPDATE products SET stock = stock - ?, sold = sold + ? WHERE id = ? AND stock >= ?");
      foreach ($lineItems as $li) {
        $take->execute([$li['qty'], $li['qty'], $li['productId'], $li['qty']]);
        if ($take->rowCount() !== 1) throw new SoldOut($li['name']);
      }
      $order['id'] = next_order_id();
      $st = db()->prepare("INSERT INTO orders (id,user_id,items,customer,subtotal,delivery_fee,total,payment_method,status,status_history,created_at,client_key,coupon_code,discount,creator_id,commission)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
      $st->execute([$order['id'],$userId,json_encode($order['items']),json_encode($order['customer']),
        $order['subtotal'],$order['deliveryFee'],$order['total'],'COD','Pending',json_encode($order['statusHistory']),$now,
        $clientKey !== '' ? $clientKey : null, $order['couponCode'], $order['discount'], $order['creatorId'], $order['commission']]);

      // upsert customer record
      $user = $userId ? user_by_id($userId) : null;
      if (!$user) $user = user_by_phone($order['customer']['phone']);
      if (!$user) {
        $user = user_create(['name'=>$order['customer']['name'],'phone'=>$order['customer']['phone'],
          'email'=>$order['customer']['email'] ?: null,'city'=>$order['customer']['city'],'address'=>$order['customer']['address']]);
      }
      user_update($user['id'], [
        'name'=>$order['customer']['name'],'phone'=>$order['customer']['phone'],
        'city'=>$order['customer']['city'],'address'=>$order['customer']['address'],
        'order_count'=>$user['orders']+1,'total_spent'=>$user['totalSpent']+$order['total'],'last_order_at'=>$now,
      ]);
      if (!$userId) { db()->prepare("UPDATE orders SET user_id=? WHERE id=?")->execute([$user['id'],$order['id']]); $order['userId']=$user['id']; }
      return $order;
    });
  } catch (SoldOut $e) {
    return ['error' => "Sorry, {$e->getMessage()} just sold out. Please adjust your cart."];
  } catch (CodeUsedUp $e) {
    return ['error' => 'That discount code has just been used up. Remove it to place your order.', 'field' => 'coupon'];
  } catch (Throwable $e) {
    // Two presses of the same checkout racing each other: the second insert
    // hits the unique key, and the first one's order is the answer.
    if ($clientKey !== '' && ($prev = order_by_client_key($clientKey))) return ['order' => $prev, 'repeat' => true];
    throw $e;
  }
  resp_cache_clear();   // stock changed

  // Count this IP only now that an order really exists.
  if ($ip !== '') rate_hit('order:' . $ip, $ip);

  // The owner's alert email is sent by the caller *after* the response has
  // been flushed. Doing it here made the customer wait on an SMTP round trip
  // to finish their checkout — and if the mail server is slow or unreachable,
  // that wait is measured in tens of seconds for an order that has already
  // been saved.
  return ['order' => $order];
}

// Email the shop owner when an order arrives (PHP mail, works on Hostinger).
// Set ORDER_NOTIFY_TO (or CONTACT_EMAIL) in .env to receive these.
/**
 * Emails the owner that an order has come in. ORDER_NOTIFY_TO may list several
 * addresses separated by commas; each gets its own copy. This runs after the
 * customer already has their answer, so a slow mail server never holds up a
 * checkout. A failed send is written to the error log; /api/diag/mail tests
 * the mail settings.
 */
function notify_order(array $o): void {
  $list = preg_split('/[,;\s]+/', (string) env('ORDER_NOTIFY_TO', env('CONTACT_EMAIL', '')));
  $to = array_values(array_filter($list, fn($a) => filter_var($a, FILTER_VALIDATE_EMAIL)));
  if (!$to) return;

  $cur = cfg()['currency'];
  $money = fn($n) => $cur . ' ' . number_format((int) $n);
  $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
  $c = $o['customer'];
  $admin = rtrim((string) env('ADMIN_URL', 'https://admin.fudgio.com'), '/');
  $delivery = $o['deliveryFee'] == 0 ? 'FREE' : $money($o['deliveryFee']);

  $lines = ''; $rows = '';
  foreach ($o['items'] as $li) {
    $what = "{$li['qty']} x {$li['name']}" . ($li['size'] ? " ({$li['size']})" : '');
    $lines .= "- $what - " . $money($li['lineTotal']) . "\n";
    $rows  .= '<tr><td style="padding:6px 0">' . $h($what) . '</td><td style="padding:6px 0;text-align:right">' . $h($money($li['lineTotal'])) . '</td></tr>';
  }

  $text = "New Fudgio order {$o['id']}\n\n"
    . "Name: {$c['name']}\nPhone: {$c['phone']}\n" . (!empty($c['email']) ? "Email: {$c['email']}\n" : '')
    . "City: {$c['city']}\nAddress: {$c['address']}\n" . (!empty($c['notes']) ? "Notes: {$c['notes']}\n" : '')
    . "\nItems:\n$lines\nSubtotal: " . $money($o['subtotal'])
    . (!empty($o['discount']) ? "\nDiscount ({$o['couponCode']}): -" . $money($o['discount']) : '')
    . "\nDelivery: $delivery"
    . "\nTOTAL: " . $money($o['total']) . " (Cash on Delivery)\n\nOpen the admin to confirm it: $admin\n";

  $html = '<div style="font-family:Arial,sans-serif;max-width:520px;color:#111">'
    . '<h2 style="margin:0 0 4px">New order ' . $h($o['id']) . '</h2>'
    . '<p style="margin:0 0 16px;color:#555">' . $h($money($o['total'])) . ' · Cash on Delivery</p>'
    . '<p style="margin:0 0 16px;line-height:1.5"><b>' . $h($c['name']) . '</b><br>' . $h($c['phone'])
    . (!empty($c['email']) ? '<br>' . $h($c['email']) : '') . '<br>' . $h($c['address']) . ', ' . $h($c['city'])
    . (!empty($c['notes']) ? '<br><i>Note: ' . $h($c['notes']) . '</i>' : '') . '</p>'
    . '<table style="width:100%;border-collapse:collapse;border-top:1px solid #ddd">' . $rows
    . (!empty($o['discount']) ? '<tr><td style="padding:6px 0">Discount (' . $h($o['couponCode']) . ')</td><td style="padding:6px 0;text-align:right">-' . $h($money($o['discount'])) . '</td></tr>' : '')
    . '<tr><td style="padding:6px 0;border-top:1px solid #ddd">Delivery</td><td style="padding:6px 0;border-top:1px solid #ddd;text-align:right">' . $h($delivery) . '</td></tr>'
    . '<tr><td style="padding:8px 0;font-weight:bold">Total</td><td style="padding:8px 0;text-align:right;font-weight:bold">' . $h($money($o['total'])) . '</td></tr></table>'
    . '<p style="margin:18px 0 0"><a href="' . $h($admin) . '" style="background:#ff6a13;color:#fff;padding:10px 16px;border-radius:8px;text-decoration:none;font-weight:bold">Open the admin</a></p></div>';

  $subject = "New order {$o['id']} - " . $money($o['total']) . ' (COD)';
  foreach ($to as $addr) {
    [$ok, $err] = send_mail($addr, $subject, $text, $html);
    if (!$ok) error_log("Fudgio: order email for {$o['id']} to $addr failed: $err");
  }
}
function orders_all(?string $userId = null): array {
  if ($userId) { $st = db()->prepare("SELECT * FROM orders WHERE user_id=? ORDER BY created_at DESC"); $st->execute([$userId]); $rows=$st->fetchAll(); }
  else $rows = db()->query("SELECT * FROM orders ORDER BY created_at DESC")->fetchAll();
  return array_map('map_order', $rows);
}
function order_get(string $id): ?array {
  $st = db()->prepare("SELECT * FROM orders WHERE id=? LIMIT 1"); $st->execute([$id]);
  $r = $st->fetch(); return $r ? map_order($r) : null;
}
function order_update_status(string $id, string $status): array {
  $allowed = ['Pending','Confirmed','Baking','Out for Delivery','Delivered','Cancelled'];
  if (!in_array($status, $allowed, true)) return ['error' => 'Invalid status.'];
  $o = order_get($id);
  if (!$o) return ['error' => 'Order not found.'];
  if ($status === 'Cancelled' && $o['status'] !== 'Cancelled') {
    foreach ($o['items'] as $li) {
      $p = product_get($li['productId'], true);
      if ($p) product_restock($p['id'], (int)$li['qty']);
    }
    code_use_adjust($o['couponCode'], -1);   // a cancelled order gives its code use back
  } elseif ($o['status'] === 'Cancelled' && $status !== 'Cancelled') {
    code_use_adjust($o['couponCode'], 1);
  }
  $hist = $o['statusHistory']; $hist[] = ['status'=>$status,'at'=>now_ms()];
  db()->prepare("UPDATE orders SET status=?, status_history=? WHERE id=?")->execute([$status, json_encode($hist), $id]);
  resp_cache_clear();
  return ['order' => order_get($id)];
}

/* ---------------- users ---------------- */
function user_by_id(string $id): ?array { $st=db()->prepare("SELECT * FROM users WHERE id=? LIMIT 1"); $st->execute([$id]); $r=$st->fetch(); return $r?map_user($r):null; }
function user_row_by_email(string $email): ?array { $st=db()->prepare("SELECT * FROM users WHERE email=? LIMIT 1"); $st->execute([strtolower($email)]); $r=$st->fetch(); return $r?:null; }
function user_by_phone(string $phone): ?array { $st=db()->prepare("SELECT * FROM users WHERE phone=? LIMIT 1"); $st->execute([$phone]); $r=$st->fetch(); return $r?map_user($r):null; }
function user_create(array $u): array {
  $id = gen_id();
  $st = db()->prepare("INSERT INTO users (id,name,email,phone,password_hash,google_id,avatar_url,city,address,order_count,total_spent,created_at,last_login_at)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
  $st->execute([$id,$u['name']??null,isset($u['email'])?strtolower((string)$u['email']):null,$u['phone']??null,
    $u['passwordHash']??null,$u['googleId']??null,$u['avatarUrl']??null,$u['city']??null,$u['address']??null,
    (int)($u['orders']??0),(int)($u['totalSpent']??0),now_ms(),now_ms()]);
  return user_by_id($id);
}
function user_update(string $id, array $patch): ?array {
  $cols = ['name'=>'name','email'=>'email','phone'=>'phone','password_hash'=>'password_hash',
    'avatar_url'=>'avatar_url','city'=>'city','address'=>'address','order_count'=>'order_count',
    'total_spent'=>'total_spent','last_order_at'=>'last_order_at','last_login_at'=>'last_login_at'];
  $sets = []; $vals = [];
  foreach ($patch as $k=>$v) { if (isset($cols[$k])) { $sets[]="$k=?"; $vals[]=$v; } }
  if ($sets) { $vals[]=$id; db()->prepare("UPDATE users SET ".implode(',',$sets)." WHERE id=?")->execute($vals); }
  return user_by_id($id);
}
function users_all(): array {
  $rows = db()->query("SELECT * FROM users ORDER BY COALESCE(last_order_at, created_at) DESC")->fetchAll();
  return array_map('map_user', $rows);
}

/* ---------------- order delete ---------------- */
function order_delete(string $id): bool {
  $o = order_get($id);
  if (!$o) return false;
  // restock if it wasn't cancelled
  if ($o['status'] !== 'Cancelled') {
    foreach ($o['items'] as $li) {
      $p = product_get($li['productId'], true);
      if ($p) product_restock($p['id'], (int)$li['qty']);
    }
    code_use_adjust($o['couponCode'], -1);
  }
  db()->prepare("DELETE FROM orders WHERE id=?")->execute([$id]);
  resp_cache_clear();
  return true;
}

/* ---------------- settings (store config editable from admin) ---------------- */
function settings_get(): array {
  $c = cfg();
  $defaults = ['deliveryFee'=>$c['deliveryFee'], 'freeDeliveryOver'=>$c['freeDeliveryOver'], 'storeOpen'=>true, 'announcement'=>''];
  try {
    $row = db()->query("SELECT v FROM settings WHERE k='store'")->fetch();
    if ($row) return array_merge($defaults, jdec($row['v'], []));
  } catch (Throwable $e) {}
  return $defaults;
}
function settings_set(array $patch): array {
  $cur = settings_get();
  if (isset($patch['deliveryFee'])) $cur['deliveryFee'] = max(0,(int)$patch['deliveryFee']);
  if (isset($patch['freeDeliveryOver'])) $cur['freeDeliveryOver'] = max(0,(int)$patch['freeDeliveryOver']);
  if (isset($patch['storeOpen'])) $cur['storeOpen'] = !!$patch['storeOpen'];
  if (isset($patch['announcement'])) $cur['announcement'] = (string)$patch['announcement'];
  $v = json_encode($cur);
  db_upsert('settings', 'k', 'v', 'store', $v);
  resp_cache_clear();   // the storefront answer changed
  return $cur;
}
/** Stores a small JSON note in settings under $key (diagnostics the admin reads). */
function settings_note(string $key, array $value): void {
  try { db_upsert('settings', 'k', 'v', $key, json_encode($value)); } catch (Throwable $e) {}
}
function settings_note_get(string $key): ?array {
  try {
    $st = db()->prepare("SELECT v FROM settings WHERE k=?"); $st->execute([$key]);
    $v = $st->fetchColumn();
    return is_string($v) ? (json_decode($v, true) ?: null) : null;
  } catch (Throwable $e) { return null; }
}

/* ---------------- admin accounts ----------------
   The owner signs in with ADMIN_TOKEN and can do everything, including adding
   staff. Each staff account has its own password and a list of the admin
   sections it may use. The API checks that list on every request, so hiding a
   section in the dashboard is not what protects it.

   Signing in hands out a session token; only its hash is stored. Each session
   also stores a fingerprint of the password it was opened with, so changing a
   staff password — or rotating ADMIN_TOKEN — signs that person out everywhere. */

const ADMIN_SESSION_MS = 30 * 86400000;

/** The sections an owner can grant, in the order the dashboard lists them. */
function admin_perms(): array {
  return [
    'dashboard'     => 'Dashboard — sales and visitor numbers',
    'orders'        => 'Orders — see them, change status, export',
    'orders_delete' => 'Delete orders',
    'products'      => 'Products & stock',
    'customers'     => 'Customers',
    'marketing'     => 'Discount codes & creators',
    'settings'      => 'Store settings — delivery fee, open/closed, slogan',
  ];
}
function admin_clean_perms($perms): array {
  $want = is_array($perms) ? $perms : [];
  $out = array_values(array_filter(array_keys(admin_perms()), fn($k) => in_array($k, $want, true)));
  // Deleting orders means nothing without seeing them.
  if (in_array('orders_delete', $out, true) && !in_array('orders', $out, true)) $out = array_values(array_diff($out, ['orders_delete']));
  return $out;
}
function admin_can(array $a, string $perm): bool {
  if (!empty($a['owner'])) return true;
  return $perm !== 'owner' && in_array($perm, $a['perms'] ?? [], true);
}

function admin_owner_name(): string {
  try {
    $v = db()->query("SELECT v FROM settings WHERE k='adminOwner'")->fetchColumn();
    if (is_string($v) && trim($v) !== '') return $v;
  } catch (Throwable $e) {}
  return 'Owner';
}
function admin_owner(): array {
  return ['id'=>'owner', 'name'=>admin_owner_name(), 'owner'=>true, 'perms'=>array_keys(admin_perms()), 'active'=>true];
}
function map_admin(array $r): array {
  return ['id'=>$r['id'], 'name'=>$r['name'], 'owner'=>false, 'perms'=>admin_clean_perms(jdec($r['perms'])),
    'active'=>(bool)$r['active'], 'createdAt'=>(int)$r['created_at'],
    'lastLoginAt'=>$r['last_login_at'] !== null ? (int)$r['last_login_at'] : null];
}
function admin_user_row(string $id): ?array {
  $st = db()->prepare("SELECT * FROM admin_users WHERE id=? LIMIT 1");
  $st->execute([$id]);
  return $st->fetch() ?: null;
}
function admin_users_all(): array {
  return array_map('map_admin', db()->query("SELECT * FROM admin_users ORDER BY created_at ASC")->fetchAll());
}
/** Who appears in the sign-in list: the owner first, then active staff. Names only. */
function admin_accounts(): array {
  $list = [['id'=>'owner', 'name'=>admin_owner_name()]];
  foreach (db()->query("SELECT id, name FROM admin_users WHERE active=1 ORDER BY name ASC")->fetchAll() as $r)
    $list[] = ['id'=>$r['id'], 'name'=>$r['name']];
  return $list;
}

function admin_lower(string $s): string { return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s); }
/** A clean display name, or an error if it is empty, too long or already in the list. */
function admin_name_check($name, string $exceptId = ''): array {
  $name = trim((string) preg_replace('/\s+/u', ' ', (string)$name));
  if ($name === '') return ['error'=>'Please enter a name.'];
  if (strlen($name) > 120 || (function_exists('mb_strlen') && mb_strlen($name, 'UTF-8') > 60)) return ['error'=>'That name is too long (60 characters at most).'];
  $key = admin_lower($name);
  if ($exceptId !== 'owner' && admin_lower(admin_owner_name()) === $key) return ['error'=>'That name is already in the list.'];
  foreach (db()->query("SELECT id, name FROM admin_users")->fetchAll() as $r)
    if ($r['id'] !== $exceptId && admin_lower((string)$r['name']) === $key) return ['error'=>'That name is already in the list.'];
  return ['name'=>$name];
}
function admin_password_check($pass): ?string {
  if (!is_string($pass) || strlen($pass) < 8) return 'Passwords need at least 8 characters.';
  if (strlen($pass) > 200) return 'That password is too long.';
  return null;
}

function admin_user_create(array $d): array {
  $n = admin_name_check($d['name'] ?? '');
  if (isset($n['error'])) return $n;
  if ($e = admin_password_check($d['password'] ?? '')) return ['error'=>$e];
  $id = gen_id();
  db()->prepare("INSERT INTO admin_users (id, name, password_hash, perms, active, created_at) VALUES (?,?,?,?,1,?)")
    ->execute([$id, $n['name'], password_hash($d['password'], PASSWORD_BCRYPT), json_encode(admin_clean_perms($d['perms'] ?? [])), now_ms()]);
  return ['user'=>map_admin(admin_user_row($id))];
}
function admin_user_update(string $id, array $d): array {
  $r = admin_user_row($id);
  if (!$r) return ['error'=>'Not found'];
  $name = $r['name']; $hash = $r['password_hash']; $perms = jdec($r['perms']); $active = (int)$r['active'];
  if (array_key_exists('name', $d)) { $n = admin_name_check($d['name'], $id); if (isset($n['error'])) return $n; $name = $n['name']; }
  if (isset($d['password']) && $d['password'] !== '') {
    if ($e = admin_password_check($d['password'])) return ['error'=>$e];
    $hash = password_hash($d['password'], PASSWORD_BCRYPT);
  }
  if (array_key_exists('perms', $d)) $perms = admin_clean_perms($d['perms']);
  if (array_key_exists('active', $d)) $active = $d['active'] ? 1 : 0;
  db()->prepare("UPDATE admin_users SET name=?, password_hash=?, perms=?, active=? WHERE id=?")
    ->execute([$name, $hash, json_encode(admin_clean_perms($perms)), $active, $id]);
  if (!$active) db()->prepare("DELETE FROM admin_sessions WHERE user_id=?")->execute([$id]);
  return ['user'=>map_admin(admin_user_row($id))];
}
function admin_user_delete(string $id): bool {
  db()->prepare("DELETE FROM admin_sessions WHERE user_id=?")->execute([$id]);
  $st = db()->prepare("DELETE FROM admin_users WHERE id=?");
  $st->execute([$id]);
  return $st->rowCount() > 0;
}
function admin_owner_rename($name): array {
  $n = admin_name_check($name, 'owner');
  if (isset($n['error'])) return $n;
  db_upsert('settings', 'k', 'v', 'adminOwner', $n['name']);
  return ['user'=>admin_owner()];
}

/** What a session is tied to: the owner password, or a staff password hash. */
function admin_fingerprint(string $secret): string { return hash('sha256', 'fudgio-admin|' . $secret); }

/** Checks a password for 'owner' or a staff id. Returns the account, or null. */
function admin_check_password(string $who, string $password): ?array {
  if ($who === 'owner') return hash_equals(cfg()['adminToken'], $password) ? admin_owner() : null;
  $r = admin_user_row($who);
  if (!$r || !(int)$r['active'] || !password_verify($password, (string)$r['password_hash'])) return null;
  db()->prepare("UPDATE admin_users SET last_login_at=? WHERE id=?")->execute([now_ms(), $who]);
  return map_admin($r);
}
function admin_session_start(array $a): string {
  $token = 's.' . bin2hex(random_bytes(32));
  $fp = $a['owner'] ? admin_fingerprint(cfg()['adminToken']) : admin_fingerprint((string)admin_user_row($a['id'])['password_hash']);
  db()->prepare("DELETE FROM admin_sessions WHERE expires_at < ?")->execute([now_ms()]);
  db()->prepare("INSERT INTO admin_sessions (id, user_id, fp, created_at, expires_at) VALUES (?,?,?,?,?)")
    ->execute([hash('sha256', $token), $a['id'], $fp, now_ms(), now_ms() + ADMIN_SESSION_MS]);
  return $token;
}
function admin_session_end(string $token): void {
  db()->prepare("DELETE FROM admin_sessions WHERE id=?")->execute([hash('sha256', $token)]);
}
/**
 * The account behind an x-admin-token value: a session token from signing in,
 * or the owner password itself (how the dashboard signed in before there were
 * staff accounts, so a browser already signed in keeps working).
 */
function admin_from_token(string $token): ?array {
  if ($token === '') return null;
  if (str_starts_with($token, 's.')) {
    $st = db()->prepare("SELECT user_id, fp FROM admin_sessions WHERE id=? AND expires_at > ? LIMIT 1");
    $st->execute([hash('sha256', $token), now_ms()]);
    $s = $st->fetch();
    if (!$s) return null;
    if ($s['user_id'] === 'owner')
      return hash_equals(admin_fingerprint(cfg()['adminToken']), (string)$s['fp']) ? admin_owner() : null;
    $r = admin_user_row((string)$s['user_id']);
    if (!$r || !(int)$r['active'] || !hash_equals(admin_fingerprint((string)$r['password_hash']), (string)$s['fp'])) return null;
    return map_admin($r);
  }
  return hash_equals(cfg()['adminToken'], $token) ? admin_owner() : null;
}

function orders_csv(): string {
  $rows = orders_all();
  $out = "Order,Date,Name,Phone,Email,City,Address,Items,Discount code,Discount,Total,Payment,Status\n";
  foreach ($rows as $o) {
    $items = implode('; ', array_map(fn($li)=>"{$li['qty']}x {$li['name']}".($li['size']?" ({$li['size']})":''), $o['items']));
    $c = $o['customer'];
    $cells = [$o['id'], date('Y-m-d H:i', (int)($o['createdAt']/1000)), $c['name']??'', $c['phone']??'', $c['email']??'',
      $c['city']??'', $c['address']??'', $items, $o['couponCode'] ?? '', $o['discount'], $o['total'], $o['paymentMethod'], $o['status']];
    $out .= implode(',', array_map(fn($x)=>'"'.str_replace('"','""',(string)$x).'"', $cells)) . "\n";
  }
  return $out;
}

/* ---------------- generic rate limiting ---------------- */
function rate_hit(string $bucket, string $ip): void {
  try {
    db()->prepare("INSERT INTO rate_hits (id,bucket,ip,created_at) VALUES (?,?,?,?)")
       ->execute([gen_id(), $bucket, $ip, now_ms()]);
    // Clear out anything older than a day now and then, not on every hit:
    // under load that DELETE was a second write for every request.
    if (mt_rand(1, 200) === 1) db()->prepare("DELETE FROM rate_hits WHERE created_at < ?")->execute([now_ms() - 86400000]);
  } catch (Throwable $e) {}
}
function rate_count(string $bucket, int $windowMs): int {
  try {
    $st = db()->prepare("SELECT COUNT(*) c FROM rate_hits WHERE bucket=? AND created_at > ?");
    $st->execute([$bucket, now_ms() - $windowMs]);
    return (int) $st->fetch()['c'];
  } catch (Throwable $e) { return 0; }
}

/* ---------------- CAPTCHA ----------------
   A self-contained image challenge, used to keep automated bulk ordering off
   the checkout. Deliberately not reCAPTCHA: that needs a project id and API
   key to verify server-side, and without them the check silently passes,
   which is worse than no check at all because it looks like protection.

   The answer is never sent to the browser. The image is generated once,
   returned inline as a data URI, and only a hash of the answer is stored, so
   there is no plaintext code sitting in the database and no second endpoint
   that could be used to fish for one. Each challenge is single use.
   ---------------------------------------------------------------------- */

/** Characters that cannot be confused with each other once distorted. */
const CAPTCHA_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const CAPTCHA_LEN      = 5;
const CAPTCHA_TTL_MS   = 10 * 60 * 1000;


/**
 * Issues a challenge. Returns ['id' => ..., 'image' => 'data:image/png;...'].
 * Returns ['error' => ...] when the caller is asking for them too quickly.
 */
function captcha_create(string $ip): array {

  // One machine should not be able to pull thousands of challenges looking
  // for one it has already solved, or just to burn CPU drawing images.
  if ($ip !== '' && rate_count('captcha:' . $ip, 3600000) >= (int) env('MAX_CAPTCHA_PER_IP', '120'))
    return ['error' => 'Too many attempts. Please try again later.'];
  if ($ip !== '') rate_hit('captcha:' . $ip, $ip);

  $code = '';
  $max = strlen(CAPTCHA_ALPHABET) - 1;
  for ($i = 0; $i < CAPTCHA_LEN; $i++) $code .= CAPTCHA_ALPHABET[random_int(0, $max)];

  $id  = gen_id();
  $now = now_ms();
  db()->prepare("INSERT INTO captcha (id, answer_hash, expires_at, attempts, used, created_at) VALUES (?,?,?,0,0,?)")
     ->execute([$id, captcha_hash($code), $now + CAPTCHA_TTL_MS, $now]);

  // Occasional cleanup so the table cannot grow without bound.
  if (mt_rand(1, 20) === 1) { try { db()->prepare("DELETE FROM captcha WHERE expires_at < ?")->execute([$now - 3600000]); } catch (Throwable $e) {} }

  // Without the GD image library the challenge used to be refused outright,
  // which stopped every checkout. A drawn SVG is weaker but keeps the shop open.
  $img = captcha_image_data($code);
  if ($img === '') $img = captcha_svg_data($code);
  return ['id' => $id, 'image' => $img];
}
/** The challenge drawn as an SVG (no GD needed): tilted letters over noise. */
function captcha_svg_data(string $code): string {
  $w = 220; $h = 70; $out = '';
  for ($i = 0; $i < 7; $i++)
    $out .= sprintf('<line x1="%d" y1="%d" x2="%d" y2="%d" stroke="%s" stroke-width="%d" opacity=".55"/>',
      random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), random_int(0, 1) ? '#ff6a13' : '#ff2e88', random_int(1, 3));
  for ($i = 0, $n = strlen($code); $i < $n; $i++) {
    $x = 22 + $i * 38 + random_int(-4, 4); $y = 48 + random_int(-6, 6);
    $out .= sprintf('<text x="%d" y="%d" transform="rotate(%d %d %d)" font-family="Arial,Helvetica,sans-serif" font-size="%d" font-weight="700" fill="#0b0a0a">%s</text>',
      $x, $y, random_int(-24, 24), $x, $y, random_int(32, 40), $code[$i]);
  }
  for ($i = 0; $i < 60; $i++)
    $out .= sprintf('<circle cx="%d" cy="%d" r="1.2" fill="%s"/>', random_int(0, $w), random_int(0, $h), random_int(0, 1) ? '#ff6a13' : '#ff2e88');
  return 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '"><rect width="100%" height="100%" fill="#fff"/>' . $out . '</svg>');
}

/** Answers are compared case-insensitively, so hash the normalised form. */
function captcha_hash(string $code): string {
  return hash('sha256', strtoupper(trim($code)) . '|' . env('COOKIE_SECRET', 'fudgio-captcha'));
}

/**
 * Checks an answer and consumes the challenge. Every outcome invalidates it —
 * a wrong answer cannot be retried against the same image.
 */
function captcha_check(string $id, string $answer): array {
  $id = trim($id);
  $answer = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $answer));
  if ($id === '' || $answer === '') return ['error' => 'Please enter the code from the image.'];

  $st = db()->prepare("SELECT * FROM captcha WHERE id=? LIMIT 1");
  $st->execute([$id]);
  $row = $st->fetch(); $st->closeCursor();   // finish the read before the write below
  if (!$row)                                    return ['error' => 'That code has expired. Please try the new image.'];
  if ((int)$row['used'] === 1)                  return ['error' => 'That code has already been used. Please try the new image.'];
  if (now_ms() > (int)$row['expires_at'])       return ['error' => 'That code has expired. Please try the new image.'];

  // Consume it either way, so a single image can never be brute-forced.
  db()->prepare("UPDATE captcha SET used=1, attempts=attempts+1 WHERE id=?")->execute([$id]);

  if (!hash_equals((string)$row['answer_hash'], captcha_hash($answer)))
    return ['error' => 'That code was not correct. Please try the new image.'];

  return ['ok' => true];
}

/**
 * Draws the challenge and returns it as a PNG data URI.
 *
 * Each character is drawn into its own small canvas with a built-in GD font,
 * scaled up and rotated before being pasted down. That gives per-character
 * distortion without needing a TTF file on the server, which shared hosting
 * cannot be relied on to have.
 */
function captcha_image_data(string $code): string {
  $w = 220; $h = 70;
  if (!function_exists('imagecreatetruecolor')) return '';   // no GD: caller falls back

  $im = imagecreatetruecolor($w, $h);
  $white  = imagecolorallocate($im, 255, 255, 255);
  imagefilledrectangle($im, 0, 0, $w, $h, $white);

  // Brand-coloured speckle, light enough to leave the characters readable.
  $orange = imagecolorallocate($im, 255, 106, 19);
  $pink   = imagecolorallocate($im, 255, 46, 136);
  for ($i = 0; $i < 260; $i++) {
    imagesetpixel($im, random_int(0, $w - 1), random_int(0, $h - 1), random_int(0, 1) ? $orange : $pink);
  }
  for ($i = 0; $i < 3; $i++) {
    imageline($im, random_int(0, 30), random_int(0, $h), random_int($w - 30, $w), random_int(0, $h),
      random_int(0, 1) ? $orange : $pink);
  }

  $black = imagecolorallocate($im, 11, 10, 10);
  $slotW = (int) floor(($w - 24) / CAPTCHA_LEN);

  // Built-in font 5 draws a glyph at exactly 9x15px, so the tile is sized to
  // that: any larger and the character ends up as a small mark floating in a
  // mostly-empty tile once it is scaled up.
  for ($i = 0; $i < CAPTCHA_LEN; $i++) {
    $ch = $code[$i];
    $tw = 9; $th = 15;
    $tile = imagecreatetruecolor($tw, $th);
    $tbg = imagecolorallocate($tile, 255, 0, 255);          // magenta = the key colour
    imagefilledrectangle($tile, 0, 0, $tw, $th, $tbg);
    imagecolortransparent($tile, $tbg);
    $tfg = imagecolorallocate($tile, 11, 10, 10);
    imagestring($tile, 5, 0, 0, $ch, $tfg);                 // built-in font, no TTF needed

    // Scale up, then rotate. Nearest-neighbour (imagecopyresized) keeps the
    // strokes solid; resampling at this ratio turns them into grey mush.
    $sw = 38; $sh = 56;
    $big = imagecreatetruecolor($sw, $sh);
    $bbg = imagecolorallocate($big, 255, 0, 255);
    imagefilledrectangle($big, 0, 0, $sw, $sh, $bbg);
    imagecolortransparent($big, $bbg);
    imagecopyresized($big, $tile, 0, 0, 0, 0, $sw, $sh, $tw, $th);

    $rot = imagerotate($big, random_int(-22, 22), $bbg);
    imagecolortransparent($rot, $bbg);

    $x = 10 + $i * $slotW + random_int(-2, 2);
    $y = (int) (($h - imagesy($rot)) / 2) + random_int(-4, 4);
    imagecopy($im, $rot, $x, $y, 0, 0, imagesx($rot), imagesy($rot));

    imagedestroy($tile); imagedestroy($big); imagedestroy($rot);
  }

  // One thin stroke over the glyphs, to frustrate naive segmenting without
  // making the code itself hard for a person to read.
  imageline($im, 0, random_int(16, $h - 16), $w, random_int(16, $h - 16), $black);

  ob_start();
  imagepng($im);
  $png = ob_get_clean();
  imagedestroy($im);
  return 'data:image/png;base64,' . base64_encode($png);
}

/* ---------------- phone verification (SMS) ----------------
   Email codes were reaching spam and, for this shop's customers, a phone is
   simply the more reliable channel. The code is stored hashed and the number
   is normalised to E.164 first, so 0300-1234567 and +92 300 1234567 are the
   same record rather than two.

   Sending an SMS costs money, which makes /api/verify/phone/send a target
   worth abusing on its own. It is CAPTCHA-gated in index.php, and the caps
   below bound the damage per number and per IP even if that is defeated.
   -------------------------------------------------------------------- */


function phone_otp_row(string $e164): ?array {
  $st = db()->prepare("SELECT * FROM phone_otp WHERE phone=? LIMIT 1");
  $st->execute([$e164]);
  return $st->fetch() ?: null;
}

/** Sends a fresh code. Returns ['ok'=>true] or ['error'=>...]. */
function phone_otp_send(string $phone, string $ip): array {
  $e164 = sms_normalise($phone);
  if ($e164 === '') return ['error' => 'Please enter a valid Pakistani mobile number, like 0300 1234567.'];
  if (!sms_ready())  return ['error' => 'Phone verification is not available right now. Please contact us to order.'];

  $now = now_ms();
  $row = phone_otp_row($e164);

  if ($row) {
    if ($row['last_sent'] !== null && $now - (int)$row['last_sent'] < 60000)
      return ['error' => 'Please wait a minute before asking for another code.'];
    if ((int)$row['sends'] >= (int) env('MAX_SMS_PER_NUMBER', '8') && $now - (int)$row['created_at'] < 86400000)
      return ['error' => 'Too many codes sent to this number today. Please try again tomorrow or contact us.'];
  }
  // Per-IP cap, so one machine cannot spray codes at many different numbers.
  if ($ip !== '' && rate_count('sms:' . $ip, 3600000) >= (int) env('MAX_SMS_PER_IP', '20'))
    return ['error' => 'Too many verification attempts. Please try again later.'];
  if ($ip !== '') rate_hit('sms:' . $ip, $ip);

  $code = str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT);
  $expires = $now + 10 * 60 * 1000;
  $brand = cfg()['brandName'];
  $text = $code . ' is your ' . $brand . ' order verification code. It expires in 10 minutes.';

  [$ok, $err] = sms_send($e164, $text);
  if (!$ok) {
    // The gateway is down or out of credit. Refusing here used to stop every
    // sale until someone noticed. The customer has already solved the security
    // image (the same check the shop uses when SMS is off), so let this
    // checkout through and record the failure for the admin to see.
    error_log('Fudgio SMS send failed to ' . $e164 . ': ' . $err);
    rate_hit('smsfail', $ip);
    // Staff can see this note, so web addresses (which may carry the gateway key) are cut out.
    settings_note('smsLastError', ['at' => $now, 'error' => substr(preg_replace('#[a-z]+://\S+#i', '[gateway address]', $err), 0, 160)]);
    $hash = password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT);
    if ($row) db()->prepare("UPDATE phone_otp SET code_hash=?, expires_at=?, attempts=0, sends=sends+1, last_sent=?, verified_at=? WHERE phone=?")
                 ->execute([$hash, $now, $now, $now, $e164]);
    else db()->prepare("INSERT INTO phone_otp (phone,code_hash,expires_at,attempts,sends,last_sent,verified_at,created_at) VALUES (?,?,?,0,1,?,?,?)")
              ->execute([$e164, $hash, $now, $now, $now, $now]);
    return ['ok' => true, 'phone' => $e164, 'verified' => true, 'smsDown' => true];
  }

  $hash = password_hash($code, PASSWORD_BCRYPT);
  if ($row) {
    db()->prepare("UPDATE phone_otp SET code_hash=?, expires_at=?, attempts=0, sends=sends+1, last_sent=?, verified_at=NULL WHERE phone=?")
       ->execute([$hash, $expires, $now, $e164]);
  } else {
    db()->prepare("INSERT INTO phone_otp (phone,code_hash,expires_at,attempts,sends,last_sent,verified_at,created_at) VALUES (?,?,?,0,1,?,NULL,?)")
       ->execute([$e164, $hash, $expires, $now, $now]);
  }
  return ['ok' => true, 'phone' => $e164];
}

/** Confirms a code. Wrong guesses are counted and capped. */
function phone_otp_check(string $phone, string $code): array {
  $e164 = sms_normalise($phone);
  if ($e164 === '') return ['error' => 'Please enter a valid Pakistani mobile number.'];
  $row = phone_otp_row($e164);
  if (!$row)                                return ['error' => 'Please ask for a code first.'];
  if ((int)$row['attempts'] >= 6)           return ['error' => 'Too many incorrect attempts. Please ask for a new code.'];
  if (now_ms() > (int)$row['expires_at'])   return ['error' => 'That code has expired. Please ask for a new one.'];

  db()->prepare("UPDATE phone_otp SET attempts=attempts+1 WHERE phone=?")->execute([$e164]);
  if (!password_verify(trim($code), (string)$row['code_hash']))
    return ['error' => 'That code is not correct. Please check and try again.'];

  db()->prepare("UPDATE phone_otp SET verified_at=?, attempts=0 WHERE phone=?")->execute([now_ms(), $e164]);
  return ['ok' => true];
}

/** A number counts as verified for a short window after confirming a code. */
function phone_is_verified(string $phone): bool {
  $e164 = sms_normalise($phone);
  if ($e164 === '') return false;
  $row = phone_otp_row($e164);
  if (!$row || $row['verified_at'] === null) return false;
  return (now_ms() - (int)$row['verified_at']) < 30 * 60 * 1000;   // 30 minutes
}

/** Single-use: clears the confirmation once an order has been placed on it. */
function phone_otp_consume(string $phone): void {
  $e164 = sms_normalise($phone);
  if ($e164 === '') return;
  try {
    db()->prepare("UPDATE phone_otp SET verified_at=NULL, code_hash='', expires_at=0 WHERE phone=?")
       ->execute([$e164]);
  } catch (Throwable $e) { /* never block an order that already succeeded */ }
}

/* ---------------- visitor tracking ---------------- */
/** How many page views this IP has recorded in the last hour (an indexed count). */
function visits_from_ip(string $ip): int {
  try {
    $st = db()->prepare("SELECT COUNT(*) FROM visits WHERE ip=? AND created_at > ?");
    $st->execute([substr($ip, 0, 64), now_ms() - 3600000]);
    return (int) $st->fetchColumn();
  } catch (Throwable $e) { return 0; }
}
function record_visit(string $page, string $visitor, string $ip, string $ref, string $ua): void {
  if (is_bot($ua)) return;   // search engines and link previews are not shoppers
  try {
    // Everything here comes from the browser, so strip markup before storing.
    $page = clean_text($page, 191);
    if ($page === '' || $page[0] !== '/') $page = '/';
    $st = db()->prepare("INSERT INTO visits (id,visitor,page,ip,referrer,ua,created_at) VALUES (?,?,?,?,?,?,?)");
    $st->execute([gen_id(), clean_text($visitor,40), $page, substr($ip,0,64),
                  clean_text($ref,255), clean_text($ua,255), now_ms()]);
    // The address is only needed for the flood guard; after a month the visit
    // keeps counting but no longer says where it came from.
    if (mt_rand(1, 500) === 1) db()->prepare("UPDATE visits SET ip=NULL WHERE created_at < ? AND ip IS NOT NULL")->execute([now_ms() - 30 * 86400000]);
  } catch (Throwable $e) { /* never break the page over analytics */ }
}
/**
 * Visitor numbers for the dashboard, counted by the database with indexes.
 * This used to load every visit ever recorded into PHP, which after a big
 * campaign (hundreds of thousands of rows) would run out of memory.
 */
function visit_stats(): array {
  $empty = ['totalViews'=>0,'uniqueVisitors'=>0,'viewsToday'=>0,'visitorsToday'=>0,'topPages'=>[],'byDay'=>[]];
  try {
    $one = function (string $sql, array $args = []) { $st = db()->prepare($sql); $st->execute($args); return (int) $st->fetchColumn(); };
    $todayStart = strtotime('today') * 1000;
    $total    = $one("SELECT COUNT(*) FROM visits");
    $unique   = $one("SELECT COUNT(DISTINCT visitor) FROM visits");
    $today    = $one("SELECT COUNT(*) FROM visits WHERE created_at >= ?", [$todayStart]);
    $uToday   = $one("SELECT COUNT(DISTINCT visitor) FROM visits WHERE created_at >= ?", [$todayStart]);
    $st = db()->prepare("SELECT page, COUNT(*) AS n FROM visits WHERE created_at >= ? GROUP BY page ORDER BY n DESC LIMIT 8");
    $st->execute([$todayStart - 29 * 86400000]);
    $topPages = array_map(fn($r) => ['page'=>$r['page'] ?: '/', 'views'=>(int)$r['n']], $st->fetchAll());
    $byDay = [];
    for ($i = 13; $i >= 0; $i--) {
      $start = strtotime("today -$i days") * 1000;
      $byDay[] = ['label'=>date('M j', (int)($start/1000)),
        'views'=>$one("SELECT COUNT(*) FROM visits WHERE created_at >= ? AND created_at < ?", [$start, $start + 86400000])];
    }
    return ['totalViews'=>$total, 'uniqueVisitors'=>$unique, 'viewsToday'=>$today, 'visitorsToday'=>$uToday,
      'topPages'=>$topPages, 'byDay'=>$byDay];
  } catch (Throwable $e) { return $empty; }
}

/** A cheap fingerprint of the order list: changes when an order is added, removed or moved on. */
function orders_signature(): array {
  $r = db()->query("SELECT COUNT(*) AS n, MAX(created_at) AS latest, SUM(LENGTH(status_history)) AS h FROM orders")->fetch();
  return ['count'=>(int)$r['n'], 'latest'=>(int)$r['latest'], 'sig'=>$r['n'] . '-' . $r['latest'] . '-' . $r['h']];
}

/**
 * Anything that stops customers ordering, in plain words, for the admin's
 * "why no orders?" card. Each check is cheap; the dashboard asks every time it
 * loads.
 */
function sales_blockers(): array {
  $out = [];
  $s = settings_get();
  if (empty($s['storeOpen']))
    $out[] = ['level'=>'stop', 'text'=>'Your store is set to CLOSED, so nobody can place an order.', 'fix'=>'Open it in Settings (or the "Open/Close store" button).'];
  $prods = products_all(true);
  $active = array_values(array_filter($prods, fn($p) => $p['active']));
  if (!$active) $out[] = ['level'=>'stop', 'text'=>'Every product is hidden, so the menu has nothing to buy.', 'fix'=>'Show at least one in Products & Stock.'];
  $out_of = array_values(array_filter($active, fn($p) => (int)$p['stock'] <= 0));
  if ($out_of && count($out_of) === count($active))
    $out[] = ['level'=>'stop', 'text'=>'Everything is out of stock, so customers see "Sold out" and cannot buy anything.', 'fix'=>'Raise the stock in Products & Stock, or use "Restock all".'];
  elseif ($out_of)
    $out[] = ['level'=>'warn', 'text'=>'Out of stock: ' . implode(', ', array_column($out_of, 'name')) . '. Customers cannot buy ' . (count($out_of) === 1 ? 'it' : 'them') . '.', 'fix'=>'Raise the stock in Products & Stock.'];
  $low = array_values(array_filter($active, fn($p) => (int)$p['stock'] > 0 && (int)$p['stock'] <= 5));
  if ($low) $out[] = ['level'=>'info', 'text'=>'Running low: ' . implode(', ', array_map(fn($p) => $p['name'] . ' (' . $p['stock'] . ' left)', $low)) . '.', 'fix'=>'Restock before it sells out.'];

  $fails = rate_count('smsfail', 86400000);
  if ($fails > 0) {
    $last = settings_note_get('smsLastError');
    $out[] = ['level'=>'warn', 'text'=>"Your SMS service failed to send $fails code" . ($fails === 1 ? '' : 's') . ' in the last 24 hours' . ($last ? ' (last error: ' . $last['error'] . ')' : '') . '. Customers can still order using the security image.', 'fix'=>'Top up or fix the SMS account, then test it at /api/diag/sms.'];
  }
  if (!function_exists('imagecreatetruecolor'))
    $out[] = ['level'=>'info', 'text'=>'The server has no GD image library, so checkout uses a simpler security image.', 'fix'=>'Turn on the "gd" PHP extension in hPanel → PHP Configuration.'];

  // Visitors but no orders for a while: something above, or the checkout itself.
  try {
    $since = now_ms() - 3 * 86400000;
    $st = db()->prepare("SELECT COUNT(*) FROM orders WHERE created_at > ?"); $st->execute([$since]); $orders = (int)$st->fetchColumn();
    $st = db()->prepare("SELECT COUNT(*) FROM sessions WHERE started_at > ?"); $st->execute([$since]); $visits = (int)$st->fetchColumn();
    $st = db()->prepare("SELECT COUNT(*) FROM sessions WHERE started_at > ? AND checkout_at IS NOT NULL"); $st->execute([$since]); $checkouts = (int)$st->fetchColumn();
    if ($orders === 0 && $visits >= 20)
      $out[] = ['level'=>'warn', 'text'=>"No orders in the last 3 days, although $visits people visited" . ($checkouts ? " and $checkouts reached checkout" : '') . '.', 'fix'=>'Check the items above, then place a test order yourself from your phone.'];
  } catch (Throwable $e) {}
  return $out;
}

/* ---------------- live visitors & shopping sessions ----------------
   Each storefront tab sends a tiny "still here" ping every 30 seconds while it
   is visible, and its cart whenever the cart changes. A ping is one UPDATE of
   one row by its key, so thousands of open tabs stay cheap. Sessions are only
   created by a page view (which is rate-limited per IP), so pings for made-up
   session ids change nothing. */
function is_bot(string $ua): bool {
  return $ua === '' || (bool) preg_match('/bot\b|bot\/|crawl|spider|slurp|facebookexternalhit|embedly|preview|lighthouse|headless|pingdom|uptime/i', $ua);
}
function device_type(string $ua): string {
  if (preg_match('/iPad|Tablet/i', $ua)) return 'tablet';
  if (preg_match('/Mobi|Android|iPhone/i', $ua)) return 'mobile';
  return 'desktop';
}
/** Where a visit came from, in words the owner recognises. */
function traffic_source(string $ref, string $utm): string {
  // Arrived through a creator's link (?ref=CODE).
  if (preg_match('/^creator[: ]([a-z0-9_-]{2,30})$/i', trim($utm), $m)) return 'Creator ' . strtoupper($m[1]);
  $utm = strtolower(trim($utm));
  if ($utm !== '') {
    $utm = substr(preg_replace('/[^a-z0-9._ -]/', '', $utm), 0, 40);
    $named = ['ig'=>'Instagram','instagram'=>'Instagram','fb'=>'Facebook','facebook'=>'Facebook','tiktok'=>'TikTok','whatsapp'=>'WhatsApp','wa'=>'WhatsApp','google'=>'Google'];
    return $named[$utm] ?? ($utm ?: 'Campaign');
  }
  $host = strtolower((string) parse_url($ref, PHP_URL_HOST));
  if ($host === '') return 'Direct';
  $host = preg_replace('/^(www|m|l|lm|web|mobile)\./', '', $host);
  if (str_ends_with($host, 'fudgio.com')) return 'Direct';
  $known = ['google'=>'Google','bing'=>'Bing','instagram'=>'Instagram','facebook'=>'Facebook','fb.'=>'Facebook',
    'tiktok'=>'TikTok','youtube'=>'YouTube','whatsapp'=>'WhatsApp','wa.me'=>'WhatsApp','t.co'=>'X / Twitter',
    'twitter'=>'X / Twitter','x.com'=>'X / Twitter','pinterest'=>'Pinterest','snapchat'=>'Snapchat',
    'reddit'=>'Reddit','duckduckgo'=>'DuckDuckGo','yahoo'=>'Yahoo','linkedin'=>'LinkedIn'];
  foreach ($known as $needle => $name) if (str_contains($host, $needle)) return $name;
  return substr($host, 0, 80);
}
/** A cart snapshot from the browser, trimmed to what the admin shows. Analytics only — never used to charge. */
function clean_cart($cart): array {
  if (!is_array($cart)) return [null, 0];
  $items = [];
  foreach (array_slice(is_array($cart['items'] ?? null) ? $cart['items'] : [], 0, 20) as $i) {
    if (!is_array($i)) continue;
    $items[] = ['id'=>clean_text($i['id'] ?? '', 40), 'size'=>clean_text($i['size'] ?? '', 40), 'qty'=>max(0, min(99, (int)($i['qty'] ?? 0)))];
  }
  return [json_encode($items), max(0, min(10000000, (int)($cart['value'] ?? 0)))];
}
/**
 * Records a page view ($pageView) or a ping against the visitor's session.
 * A page view starts the session if it is new; a ping only ever updates one.
 */
function session_touch(array $b, string $ua, bool $pageView): void {
  $sid = (string)($b['sid'] ?? ''); $vid = (string)($b['visitor'] ?? '');
  if (!preg_match('/^[a-z0-9]{8,40}$/i', $sid) || is_bot($ua)) return;
  $now = now_ms();
  $page = clean_text($b['page'] ?? '/', 191); if ($page === '' || $page[0] !== '/') $page = '/';
  $set = ['last_seen = ?', 'page = ?']; $args = [$now, $page];
  if ($pageView) $set[] = 'pages = pages + 1';
  if (array_key_exists('cart', $b)) {
    [$items, $value] = clean_cart($b['cart']);
    $set[] = 'cart_items = ?'; $set[] = 'cart_value = ?'; $args[] = $items; $args[] = $value;
    if ($value > 0) { $set[] = 'cart_at = COALESCE(cart_at, ?)'; $args[] = $now; }
  }
  if (!empty($b['checkout'])) { $set[] = 'checkout_at = COALESCE(checkout_at, ?)'; $args[] = $now; }
  try {
    $args[] = $sid; $args[] = clean_text($vid, 40);
    $st = db()->prepare('UPDATE sessions SET ' . implode(', ', $set) . ' WHERE id = ? AND visitor = ?');
    $st->execute($args);
    if ($st->rowCount() > 0 || !$pageView) return;
    [$items, $value] = clean_cart($b['cart'] ?? null);
    db()->prepare("INSERT INTO sessions (id, visitor, started_at, last_seen, page, landing, source, device, pages, cart_items, cart_value, cart_at)
      VALUES (?,?,?,?,?,?,?,?,1,?,?,?)")
      ->execute([$sid, clean_text($vid, 40), $now, $now, $page, $page,
        traffic_source((string)($b['ref'] ?? ''), (string)($b['utm'] ?? '')), device_type($ua),
        $items, $value, $value > 0 ? $now : null]);
    // Keep a few months; the occasional request tidies up.
    if (mt_rand(1, 500) === 1) db()->prepare("DELETE FROM sessions WHERE last_seen < ?")->execute([$now - 120 * 86400000]);
  } catch (Throwable $e) { /* never break a page over analytics (a racing duplicate insert lands here) */ }
}
/** Ties a placed order to the shopping session it came from. */
function session_order(string $sid, string $orderId): void {
  if (!preg_match('/^[a-z0-9]{8,40}$/i', $sid)) return;
  try { db()->prepare("UPDATE sessions SET order_id = ?, ordered_at = ?, cart_value = 0 WHERE id = ?")->execute([$orderId, now_ms(), $sid]); }
  catch (Throwable $e) {}
}

/** Who is on the shop right now: anyone seen in the last 70 seconds. */
function live_now(): array {
  $since = now_ms() - 70000;
  $st = db()->prepare("SELECT page, COUNT(*) AS n, SUM(CASE WHEN cart_value > 0 THEN 1 ELSE 0 END) AS carts FROM sessions WHERE last_seen >= ? GROUP BY page ORDER BY n DESC");
  $st->execute([$since]);
  $pages = []; $total = 0; $carts = 0;
  foreach ($st->fetchAll() as $r) { $pages[] = ['page'=>$r['page'], 'n'=>(int)$r['n']]; $total += (int)$r['n']; $carts += (int)$r['carts']; }
  return ['count'=>$total, 'withCart'=>$carts, 'pages'=>array_slice($pages, 0, 10)];
}

/**
 * Behaviour over a period ('today', '7d' or '30d'): time on site, the funnel
 * from visit to order, abandoned carts, where people come from, devices and
 * the busiest hours. All counted by the database.
 */
function insights(string $range): array {
  $now = now_ms();
  $since = $range === '30d' ? strtotime('today -29 days') * 1000 : ($range === '7d' ? strtotime('today -6 days') * 1000 : strtotime('today') * 1000);
  $q = function (string $sql, array $args = []) { $st = db()->prepare($sql); $st->execute($args); return $st; };
  $t = $q("SELECT COUNT(*) AS n, AVG(last_seen - started_at) AS avg_ms,
      SUM(CASE WHEN cart_at IS NOT NULL THEN 1 ELSE 0 END) AS carted,
      SUM(CASE WHEN checkout_at IS NOT NULL THEN 1 ELSE 0 END) AS checkout,
      SUM(CASE WHEN order_id IS NOT NULL THEN 1 ELSE 0 END) AS ordered,
      SUM(CASE WHEN pages <= 1 AND last_seen - started_at < 15000 THEN 1 ELSE 0 END) AS bounced
    FROM sessions WHERE started_at >= ?", [$since])->fetch();
  $idle = $now - 30 * 60000;   // a cart untouched for 30 minutes counts as abandoned
  $ab = $q("SELECT COUNT(*) AS n, SUM(cart_value) AS v FROM sessions WHERE started_at >= ? AND cart_value > 0 AND order_id IS NULL AND last_seen < ?", [$since, $idle])->fetch();
  $list = $q("SELECT started_at, last_seen, cart_items, cart_value, pages, device, source, landing, checkout_at FROM sessions
      WHERE started_at >= ? AND cart_value > 0 AND order_id IS NULL AND last_seen < ? ORDER BY last_seen DESC LIMIT 30", [$since, $idle])->fetchAll();
  $sources = $q("SELECT source, COUNT(*) AS n, SUM(CASE WHEN order_id IS NOT NULL THEN 1 ELSE 0 END) AS o FROM sessions WHERE started_at >= ? GROUP BY source ORDER BY n DESC LIMIT 8", [$since])->fetchAll();
  $devices = $q("SELECT device, COUNT(*) AS n FROM sessions WHERE started_at >= ? GROUP BY device ORDER BY n DESC", [$since])->fetchAll();
  $landing = $q("SELECT landing, COUNT(*) AS n FROM sessions WHERE started_at >= ? GROUP BY landing ORDER BY n DESC LIMIT 6", [$since])->fetchAll();

  // Busiest hours, in the shop's time zone, counted in SQL whatever the database.
  $off = (new DateTimeZone(date_default_timezone_get()))->getOffset(new DateTime('now'));
  $hourExpr = db_driver() === 'mysql' ? "FLOOR(MOD(started_at DIV 1000 + $off, 86400) / 3600)" : "((started_at / 1000 + $off) % 86400) / 3600";
  $hours = array_fill(0, 24, 0);
  foreach ($q("SELECT $hourExpr AS h, COUNT(*) AS n FROM sessions WHERE started_at >= ? GROUP BY $hourExpr", [$since])->fetchAll() as $r)
    $hours[max(0, min(23, (int)$r['h']))] = (int)$r['n'];

  $names = [];
  foreach (db()->query("SELECT id, slug, name FROM products")->fetchAll() as $p) { $names[$p['id']] = $p['name']; $names[$p['slug']] = $p['name']; }
  $n = (int)$t['n'];
  return [
    'range' => $range, 'live' => live_now(),
    'sessions' => $n, 'avgSeconds' => (int) round(((float)$t['avg_ms']) / 1000),
    'bounced' => (int)$t['bounced'],
    'funnel' => ['visited'=>$n, 'carted'=>(int)$t['carted'], 'checkout'=>(int)$t['checkout'], 'ordered'=>(int)$t['ordered']],
    'browsedOnly' => max(0, $n - (int)$t['carted']),
    'abandoned' => ['count'=>(int)$ab['n'], 'value'=>(int)$ab['v'], 'list'=>array_map(function ($r) use ($names) {
      $items = array_map(fn($i) => ['name'=>$names[$i['id']] ?? $i['id'], 'size'=>$i['size'], 'qty'=>$i['qty']], jdec($r['cart_items']));
      return ['startedAt'=>(int)$r['started_at'], 'lastSeen'=>(int)$r['last_seen'], 'items'=>$items, 'value'=>(int)$r['cart_value'],
        'pages'=>(int)$r['pages'], 'device'=>$r['device'], 'source'=>$r['source'], 'landing'=>$r['landing'], 'reachedCheckout'=>$r['checkout_at'] !== null];
    }, $list)],
    'sources' => array_map(fn($r) => ['source'=>$r['source'], 'sessions'=>(int)$r['n'], 'orders'=>(int)$r['o']], $sources),
    'devices' => array_map(fn($r) => ['device'=>$r['device'], 'sessions'=>(int)$r['n']], $devices),
    'landing' => array_map(fn($r) => ['page'=>$r['landing'], 'sessions'=>(int)$r['n']], $landing),
    'hours' => $hours,
  ];
}

/* ---------------- analytics ---------------- */
function analytics(): array {
  // The dashboard refreshes after every status change and new order; with a
  // lot of orders that is real work, so the answer is kept for 15 seconds and
  // thrown away as soon as any order changes.
  if (($hit = resp_cache_get('analytics', 15)) !== null && is_array($a = json_decode($hit, true))) return $a;
  $a = analytics_compute();
  resp_cache_put('analytics', json_encode($a));
  return $a;
}
function analytics_compute(): array {
  $orders = orders_all(); $products = products_all(true); $users = users_all();
  $active = array_values(array_filter($orders, fn($o)=>$o['status']!=='Cancelled'));
  $delivered = array_values(array_filter($orders, fn($o)=>$o['status']==='Delivered'));
  $revenue = array_sum(array_map(fn($o)=>$o['total'], $active));

  $per = [];
  foreach ($active as $o) foreach ($o['items'] as $li) {
    $k=$li['productId'];
    if(!isset($per[$k])) $per[$k]=['name'=>$li['name'],'emoji'=>$li['emoji'],'units'=>0,'revenue'=>0];
    $per[$k]['units']+=$li['qty']; $per[$k]['revenue']+=$li['lineTotal'];
  }
  $top = array_values($per); usort($top, fn($a,$b)=>$b['units']-$a['units']);

  $days = [];
  for ($i=13;$i>=0;$i--) {
    $start = strtotime("today -$i days")*1000; $end=$start+86400000;
    $dayOrders = array_filter($active, fn($o)=>$o['createdAt']>=$start && $o['createdAt']<$end);
    $days[] = ['label'=>date('M j', (int)($start/1000)),'orders'=>count($dayOrders),
      'revenue'=>array_sum(array_map(fn($o)=>$o['total'],$dayOrders))];
  }
  $cities = [];
  foreach ($active as $o) { $c=$o['customer']['city']??'Unknown'; $cities[$c]=($cities[$c]??0)+1; }
  arsort($cities);
  $cityBreakdown = []; foreach ($cities as $city=>$n) $cityBreakdown[]=['city'=>$city,'count'=>$n];

  $statusCounts = [];
  foreach ($orders as $o) $statusCounts[$o['status']]=($statusCounts[$o['status']]??0)+1;

  $lowStock = [];
  foreach ($products as $p) if ($p['active'] && $p['stock']<=10) $lowStock[]=['id'=>$p['id'],'name'=>$p['name'],'stock'=>$p['stock'],'emoji'=>$p['emoji']];
  usort($lowStock, fn($a,$b)=>$a['stock']-$b['stock']);

  $units = 0; foreach ($active as $o) foreach ($o['items'] as $li) $units+=$li['qty'];
  $activeProducts = array_filter($products, fn($p)=>$p['active']);
  $vs = visit_stats();

  return [
    'visits'=>$vs,
    'totals'=>[
      'revenue'=>$revenue,'orders'=>count($orders),'activeOrders'=>count($active),
      'cancelledOrders'=>count($orders)-count($active),'deliveredOrders'=>count($delivered),
      'customers'=>count($users),'unitsSold'=>$units,
      'avgOrderValue'=>count($active)?(int)round($revenue/count($active)):0,
      'products'=>count($activeProducts),
      'outOfStock'=>count(array_filter($products, fn($p)=>$p['active']&&$p['stock']===0)),
      'pendingOrders'=>count(array_filter($orders, fn($o)=>in_array($o['status'],['Pending','Confirmed','Baking'],true))),
      'pageViews'=>$vs['totalViews'], 'visitors'=>$vs['uniqueVisitors'], 'viewsToday'=>$vs['viewsToday'], 'visitorsToday'=>$vs['visitorsToday'],
    ],
    'topProducts'=>$top,'salesByDay'=>$days,'cityBreakdown'=>$cityBreakdown,
    'statusCounts'=>(object)$statusCounts,'lowStock'=>$lowStock,
  ];
}
