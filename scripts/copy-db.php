<?php
/**
 * Copies the shop's data from the database it uses now into a PostgreSQL
 * database such as Supabase, so moving does not start you from empty.
 *
 *   php scripts/copy-db.php "postgresql://postgres.xxxx:PASSWORD@aws-0-....pooler.supabase.com:6543/postgres"
 *
 * Run it on the server (SSH, or once as an hPanel cron job) BEFORE you put
 * DATABASE_URL in .env.local — while the site still reads the old database.
 *
 * Copied: products, customers, orders, page visits, settings, order numbering,
 * admin users. Not copied: short-lived things (CAPTCHAs, SMS codes, rate
 * limits, admin sign-ins — everyone simply signs in again).
 *
 * Safe to run twice: rows already in the target are skipped, never doubled.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$target = $argv[1] ?? getenv('TARGET_DATABASE_URL') ?: '';
if (!preg_match('#^postgres(ql)?://#i', $target)) {
  fwrite(STDERR, "Usage: php scripts/copy-db.php \"postgresql://user:password@host:port/postgres\"\n");
  exit(1);
}

require __DIR__ . '/../api/db.php';
if (preg_match('#^postgres(ql)?://#i', (string) env('DATABASE_URL', ''))) {
  fwrite(STDERR, "DATABASE_URL is already set, so the site already reads PostgreSQL. Remove it from .env.local while copying.\n");
  exit(1);
}

$from = db();                              // the current database, set up as usual
$fromDriver = db_driver();
$to = db_connect_pgsql($target);
db_init($to, 'pgsql');                     // creates every table and index in the target
if (db_version($to, 'pgsql') < DB_VERSION) { fwrite(STDERR, "Could not create the tables in the target database.\n"); exit(1); }

$keys = ['products' => 'id', 'users' => 'id', 'orders' => 'id', 'visits' => 'id',
         'settings' => 'k', 'counters' => 'name', 'admin_users' => 'id'];
echo "Copying from $fromDriver to PostgreSQL…\n";

// Setting up the target seeded the three brownies under new ids. Yours replace
// them, so the shop does not list each brownie twice.
$mine = $from->query("SELECT id, slug FROM products")->fetchAll();
$drop = $to->prepare("DELETE FROM products WHERE slug = ? AND id <> ?");
foreach ($mine as $p) $drop->execute([$p['slug'], $p['id']]);

foreach ($keys as $table => $key) {
  // Only columns both sides have: an old database may carry columns this version no longer uses.
  $cols = $to->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ?");
  $cols->execute([$table]);
  $targetCols = $cols->fetchAll(PDO::FETCH_COLUMN);

  $read = $from->query("SELECT * FROM $table");
  $n = 0; $batch = [];
  $flush = function () use (&$batch, $to, $table, $key, $targetCols) {
    if (!$batch) return;
    $use = array_values(array_intersect(array_keys($batch[0]), $targetCols));
    $row = '(' . implode(',', array_fill(0, count($use), '?')) . ')';
    // The counters row for order numbering must take the old value, so it can
    // carry on from the last order number instead of starting again at 1001.
    $conflict = $table === 'counters' ? "ON CONFLICT ($key) DO UPDATE SET value = GREATEST(counters.value, EXCLUDED.value)" : "ON CONFLICT ($key) DO NOTHING";
    $sql = "INSERT INTO $table (" . implode(',', $use) . ') VALUES ' . implode(',', array_fill(0, count($batch), $row)) . " $conflict";
    $args = [];
    foreach ($batch as $r) foreach ($use as $c) $args[] = $r[$c];
    $to->prepare($sql)->execute($args);
    $batch = [];
  };
  $to->beginTransaction();
  while ($r = $read->fetch()) {
    $batch[] = $r; $n++;
    if (count($batch) >= 200) $flush();
  }
  $flush();
  $to->commit();
  printf("  %-12s %d rows\n", $table, $n);
}

echo "Done. Now put DATABASE_URL in .env.local and open https://fudgio.com/api/health — it should say \"driver\":\"pgsql\".\n";
