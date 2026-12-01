<?php
// Discount codes and the creator (referral) program.
//
// A discount code takes money off an order. A creator is someone who promotes
// Fudgio to their audience: signing up gives them their own code, which takes
// a percentage off for their audience and earns them a commission on each
// order placed with it. Both percentages are set per creator in the admin.
// When the admin changes a creator's deal, the creator is emailed and sees a
// pop-up on their dashboard that they have to acknowledge.
//
// The commission on an order is fixed when the order is placed, so changing a
// creator's rate later does not rewrite what they already earned. It only
// counts as earned once the order is Delivered; a cancelled order earns nothing.
declare(strict_types=1);

const CODE_KINDS = ['percent', 'fixed', 'freeship'];
const CREATOR_STATUSES = ['pending', 'active', 'paused', 'rejected'];

/** A code as typed by anyone: letters, digits, - and _, upper case. */
function code_normalize($c): string {
  return substr(strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $c) ?? ''), 0, 30);
}
/** The last ten digits of a phone number, which is how two spellings of one number match. */
function phone_key($p): string {
  $d = preg_replace('/\D/', '', (string) $p) ?? '';
  return strlen($d) >= 10 ? substr($d, -10) : $d;
}
function money_text(int $n): string { return cfg()['currency'] . ' ' . number_format($n); }

/**
 * Sends an email after the visitor already has their answer, so a slow mail
 * server never holds up a sign-up or an admin save. (Also means a "forgot
 * password" answer takes the same time whether or not the email exists.)
 */
function mail_later(string $to, string $subject, string $text, string $tag = ''): void {
  static $registered = false;
  $GLOBALS['__fudgio_mail_queue'][] = [$to, $subject, $text, $tag];
  if ($registered) return;
  $registered = true;
  register_shutdown_function(function () {
    $q = $GLOBALS['__fudgio_mail_queue'] ?? [];
    if (!$q) return;
    ignore_user_abort(true);
    if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();         // php-fpm
    elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request(); // LiteSpeed (Hostinger)
    foreach ($q as [$to, $subject, $text, $tag]) {
      try {
        [$ok, $err] = send_mail($to, $subject, $text);
        if (!$ok) error_log("Fudgio: email ($tag) to $to failed: $err");
      } catch (Throwable $e) { error_log("Fudgio: email ($tag) to $to failed: " . $e->getMessage()); }
    }
  });
}

/* ---------------- program settings ---------------- */

function program_get(): array {
  $d = ['enabled' => true, 'discountPct' => 5, 'commissionPct' => 10, 'autoApprove' => true, 'minPayout' => 1000];
  return array_merge($d, settings_note_get('creators') ?? []);
}
function program_set(array $p): array {
  $c = program_get();
  if (array_key_exists('enabled', $p)) $c['enabled'] = (bool) $p['enabled'];
  if (array_key_exists('autoApprove', $p)) $c['autoApprove'] = (bool) $p['autoApprove'];
  if (isset($p['discountPct'])) $c['discountPct'] = max(0, min(90, (int) $p['discountPct']));
  if (isset($p['commissionPct'])) $c['commissionPct'] = max(0, min(90, (int) $p['commissionPct']));
  if (isset($p['minPayout'])) $c['minPayout'] = max(0, (int) $p['minPayout']);
  settings_note('creators', $c);
  return $c;
}

/* ---------------- discount codes ---------------- */

function discount_code_row(string $code): ?array {
  $code = code_normalize($code);
  if ($code === '') return null;
  $st = db()->prepare("SELECT * FROM discount_codes WHERE code=? LIMIT 1");
  $st->execute([$code]);
  $r = $st->fetch(); $st->closeCursor();
  return $r ?: null;
}
function discount_code_by_id(string $id): ?array {
  $st = db()->prepare("SELECT * FROM discount_codes WHERE id=? LIMIT 1");
  $st->execute([$id]);
  $r = $st->fetch(); $st->closeCursor();
  return $r ?: null;
}
function map_code(array $r): array {
  return [
    'id' => $r['id'], 'code' => $r['code'], 'kind' => $r['kind'], 'value' => (int) $r['value'],
    'minSubtotal' => (int) $r['min_subtotal'], 'maxUses' => (int) $r['max_uses'], 'uses' => (int) $r['uses'],
    'oncePerCustomer' => (bool) $r['once_per_customer'],
    'expiresAt' => $r['expires_at'] !== null ? (int) $r['expires_at'] : null,
    'active' => (bool) $r['active'], 'note' => (string) ($r['note'] ?? ''),
    'creatorId' => $r['creator_id'] ?: null, 'createdAt' => (int) $r['created_at'],
  ];
}
/** What a code takes off a basket of $subtotal rupees (delivery not included). */
function discount_amount(array $row, int $subtotal): int {
  $v = max(0, (int) $row['value']);
  if ($row['kind'] === 'percent') return min($subtotal, (int) round($subtotal * min(100, $v) / 100));
  if ($row['kind'] === 'fixed') return min($subtotal, $v);
  return 0;   // freeship: the delivery fee is waived instead
}
/** "5% off", "Rs 200 off", "Free delivery" */
function discount_label(array $row): string {
  if ($row['kind'] === 'percent') return (int) $row['value'] . '% off';
  if ($row['kind'] === 'fixed') return money_text((int) $row['value']) . ' off';
  return 'Free delivery';
}

/**
 * Whether $code can be used on a basket of $subtotal. With a phone or email it
 * also checks the rules that depend on who is ordering. Returns
 * ['row', 'discount', 'freeShip', 'label'] or ['error'].
 */
function discount_validate(string $code, int $subtotal, string $phone = '', string $email = ''): array {
  $row = discount_code_row($code);
  $bad = ['error' => 'That discount code is not valid.'];
  if (!$row || !(int) $row['active']) return $bad;
  if ($row['expires_at'] !== null && (int) $row['expires_at'] > 0 && (int) $row['expires_at'] < now_ms())
    return ['error' => 'That discount code has expired.'];
  if ((int) $row['max_uses'] > 0 && (int) $row['uses'] >= (int) $row['max_uses'])
    return ['error' => 'That discount code has already been fully used.'];
  if ((int) $row['min_subtotal'] > 0 && $subtotal < (int) $row['min_subtotal'])
    return ['error' => 'This code works on orders of ' . money_text((int) $row['min_subtotal']) . ' or more (before delivery).',
            'minSubtotal' => (int) $row['min_subtotal']];
  if ($row['creator_id']) {
    $cr = creator_row((string) $row['creator_id']);
    if (!$cr || $cr['status'] !== 'active' || !program_get()['enabled']) return $bad;
    // A creator's code is for their audience, not for themselves.
    if (($phone !== '' && phone_key($phone) !== '' && phone_key($phone) === phone_key($cr['phone']))
      || ($email !== '' && strtolower(trim($email)) === strtolower((string) $cr['email'])))
      return ['error' => 'Creators cannot use their own code — share it with your audience instead.'];
  }
  if ((int) $row['once_per_customer'] && $phone !== '') {
    $st = db()->prepare("SELECT customer FROM orders WHERE coupon_code=? AND status<>'Cancelled'");
    $st->execute([$row['code']]);
    $mine = phone_key($phone);
    foreach ($st->fetchAll() as $o) {
      if (phone_key(jdec($o['customer'])['phone'] ?? '') === $mine) { $st->closeCursor(); return ['error' => 'You have already used this code once.']; }
    }
    $st->closeCursor();
  }
  return ['row' => $row, 'discount' => discount_amount($row, $subtotal), 'freeShip' => $row['kind'] === 'freeship',
          'label' => discount_label($row)];
}

/** What the storefront needs to preview a code in the cart. */
function discount_public(array $row): array {
  $out = ['code' => $row['code'], 'kind' => $row['kind'], 'value' => (int) $row['value'],
          'minSubtotal' => (int) $row['min_subtotal'], 'label' => discount_label($row)];
  if ($row['creator_id'] && ($cr = creator_row((string) $row['creator_id']))) $out['creator'] = $cr['name'];
  return $out;
}

function codes_all(): array {
  $codes = array_map('map_code', db()->query("SELECT * FROM discount_codes ORDER BY created_at DESC")->fetchAll());
  // What each code has brought in, from orders that were not cancelled.
  $stats = [];
  foreach (db()->query("SELECT coupon_code, COUNT(*) n, SUM(total) revenue, SUM(discount) given FROM orders
                        WHERE coupon_code IS NOT NULL AND status<>'Cancelled' GROUP BY coupon_code")->fetchAll() as $r)
    $stats[$r['coupon_code']] = $r;
  // A creator's code counts every order credited to the creator, so renaming the code keeps its history.
  $byCreator = [];
  foreach (db()->query("SELECT creator_id, COUNT(*) n, SUM(total) revenue, SUM(discount) given FROM orders
                        WHERE creator_id IS NOT NULL AND status<>'Cancelled' GROUP BY creator_id")->fetchAll() as $r)
    $byCreator[$r['creator_id']] = $r;
  $names = [];
  foreach (db()->query("SELECT id, name FROM creators")->fetchAll() as $c) $names[$c['id']] = $c['name'];
  foreach ($codes as &$c) {
    $s = $c['creatorId'] ? ($byCreator[$c['creatorId']] ?? null) : ($stats[$c['code']] ?? null);
    $c['orders'] = $s ? (int) $s['n'] : 0;
    $c['revenue'] = $s ? (int) $s['revenue'] : 0;
    $c['given'] = $s ? (int) $s['given'] : 0;
    $c['creatorName'] = $c['creatorId'] ? ($names[$c['creatorId']] ?? '(deleted creator)') : null;
  }
  return $codes;
}

/** Reads and checks the fields of a code from the admin. */
function code_fields(array $d, ?array $cur = null): array {
  $f = [];
  if ($cur === null || array_key_exists('code', $d)) {
    $code = code_normalize($d['code'] ?? '');
    if (strlen($code) < 3) return ['error' => 'The code needs at least 3 letters or digits.'];
    $other = discount_code_row($code);
    if ($other && (!$cur || $other['id'] !== $cur['id'])) return ['error' => "The code $code is already in use."];
    $f['code'] = $code;
  }
  if ($cur === null || array_key_exists('kind', $d)) {
    $kind = (string) ($d['kind'] ?? 'percent');
    if (!in_array($kind, CODE_KINDS, true)) return ['error' => 'Choose percent, fixed amount or free delivery.'];
    $f['kind'] = $kind;
  }
  $kind = $f['kind'] ?? ($cur['kind'] ?? 'percent');
  if ($cur === null || array_key_exists('value', $d) || isset($f['kind'])) {
    $v = (int) ($d['value'] ?? ($cur['value'] ?? 0));
    if ($kind === 'percent' && ($v < 1 || $v > 90)) return ['error' => 'A percentage discount must be between 1 and 90.'];
    if ($kind === 'fixed' && $v < 1) return ['error' => 'Enter how many rupees the code takes off.'];
    $f['value'] = $kind === 'freeship' ? 0 : $v;
  }
  foreach (['minSubtotal' => 'min_subtotal', 'maxUses' => 'max_uses'] as $k => $col)
    if (array_key_exists($k, $d)) $f[$col] = max(0, (int) $d[$k]);
  if (array_key_exists('oncePerCustomer', $d)) $f['once_per_customer'] = $d['oncePerCustomer'] ? 1 : 0;
  if (array_key_exists('active', $d)) $f['active'] = $d['active'] ? 1 : 0;
  if (array_key_exists('note', $d)) $f['note'] = clean_text($d['note'], 200);
  if (array_key_exists('expiresAt', $d)) {
    $e = $d['expiresAt'];
    if ($e === null || $e === '' || $e === 0) $f['expires_at'] = null;
    elseif (is_numeric($e)) $f['expires_at'] = (int) $e;
    else {
      // A date from the admin's date picker means "until the end of that day" in Pakistan.
      $t = DateTime::createFromFormat('Y-m-d H:i:s', substr((string) $e, 0, 10) . ' 23:59:59', new DateTimeZone('Asia/Karachi'));
      if (!$t) return ['error' => 'That expiry date is not valid.'];
      $f['expires_at'] = $t->getTimestamp() * 1000;
    }
  }
  return ['fields' => $f];
}
function code_create(array $d): array {
  $r = code_fields($d);
  if (isset($r['error'])) return $r;
  $f = $r['fields'] + ['min_subtotal' => 0, 'max_uses' => 0, 'once_per_customer' => 0, 'active' => 1, 'note' => '', 'expires_at' => null];
  $id = gen_id();
  db()->prepare("INSERT INTO discount_codes (id,code,kind,value,min_subtotal,max_uses,uses,once_per_customer,expires_at,active,note,creator_id,created_at)
    VALUES (?,?,?,?,?,?,0,?,?,?,?,?,?)")
    ->execute([$id, $f['code'], $f['kind'], $f['value'], $f['min_subtotal'], $f['max_uses'], $f['once_per_customer'],
               $f['expires_at'], $f['active'], $f['note'], $d['creatorId'] ?? null, now_ms()]);
  return ['code' => map_code(discount_code_by_id($id))];
}
function code_update(string $id, array $d): array {
  $cur = discount_code_by_id($id);
  if (!$cur) return ['error' => 'Not found'];
  $r = code_fields($d, $cur);
  if (isset($r['error'])) return $r;
  $f = $r['fields'];
  if (!$f) return ['code' => map_code($cur)];
  $sets = implode(',', array_map(fn($c) => "$c=?", array_keys($f)));
  db()->prepare("UPDATE discount_codes SET $sets WHERE id=?")->execute([...array_values($f), $id]);
  // A creator's code and the creator's record name the same code and percentage.
  if ($cur['creator_id']) {
    if (isset($f['code'])) db()->prepare("UPDATE creators SET code=? WHERE id=?")->execute([$f['code'], $cur['creator_id']]);
    if (isset($f['value']) && ($f['kind'] ?? $cur['kind']) === 'percent')
      db()->prepare("UPDATE creators SET discount_pct=? WHERE id=?")->execute([$f['value'], $cur['creator_id']]);
  }
  return ['code' => map_code(discount_code_by_id($id))];
}
function code_delete(string $id): bool {
  $cur = discount_code_by_id($id);
  if (!$cur) return false;
  // Orders keep the code's name, so their history still reads correctly.
  db()->prepare("DELETE FROM discount_codes WHERE id=?")->execute([$id]);
  return true;
}
/** Gives a use back to a code when its order is cancelled or deleted (and takes it again if un-cancelled). */
function code_use_adjust(?string $code, int $by): void {
  if (!$code) return;
  if ($by < 0) db()->prepare("UPDATE discount_codes SET uses = uses - 1 WHERE code=? AND uses > 0")->execute([$code]);
  else db()->prepare("UPDATE discount_codes SET uses = uses + 1 WHERE code=?")->execute([$code]);
}

/* ---------------- creators ---------------- */

function creator_row(string $id): ?array {
  if ($id === '') return null;
  $st = db()->prepare("SELECT * FROM creators WHERE id=? LIMIT 1");
  $st->execute([$id]);
  $r = $st->fetch(); $st->closeCursor();
  return $r ?: null;
}
function creator_by_email(string $email): ?array {
  $st = db()->prepare("SELECT * FROM creators WHERE email=? LIMIT 1");
  $st->execute([strtolower(trim($email))]);
  $r = $st->fetch(); $st->closeCursor();
  return $r ?: null;
}
function creator_link(string $code): string {
  return rtrim((string) env('SITE_URL', 'https://fudgio.com'), '/') . '/?ref=' . rawurlencode($code);
}

/** Orders, sales and money for one creator (or every creator when $id is ''). */
function creator_stats(string $id = ''): array {
  $where = $id !== '' ? 'WHERE creator_id=?' : 'WHERE creator_id IS NOT NULL';
  $st = db()->prepare("SELECT creator_id, status, COUNT(*) n, SUM(subtotal - discount) sales, SUM(commission) comm
                       FROM orders $where GROUP BY creator_id, status");
  $st->execute($id !== '' ? [$id] : []);
  $by = [];
  foreach ($st->fetchAll() as $r) {
    $c = &$by[$r['creator_id']];
    $c ??= ['orders' => 0, 'delivered' => 0, 'open' => 0, 'cancelled' => 0, 'sales' => 0, 'earned' => 0, 'pending' => 0, 'paid' => 0];
    $n = (int) $r['n'];
    if ($r['status'] === 'Cancelled') { $c['cancelled'] += $n; continue; }
    $c['orders'] += $n;
    $c['sales'] += (int) $r['sales'];
    if ($r['status'] === 'Delivered') { $c['delivered'] += $n; $c['earned'] += (int) $r['comm']; }
    else { $c['open'] += $n; $c['pending'] += (int) $r['comm']; }
    unset($c);
  }
  $st = db()->prepare("SELECT creator_id, SUM(amount) paid FROM creator_payouts " . ($id !== '' ? 'WHERE creator_id=?' : '') . " GROUP BY creator_id");
  $st->execute($id !== '' ? [$id] : []);
  foreach ($st->fetchAll() as $r) {
    $by[$r['creator_id']] ??= ['orders' => 0, 'delivered' => 0, 'open' => 0, 'cancelled' => 0, 'sales' => 0, 'earned' => 0, 'pending' => 0, 'paid' => 0];
    $by[$r['creator_id']]['paid'] = (int) $r['paid'];
  }
  foreach ($by as &$c) $c['balance'] = $c['earned'] - $c['paid'];
  return $by;
}
function creator_empty_stats(): array {
  return ['orders' => 0, 'delivered' => 0, 'open' => 0, 'cancelled' => 0, 'sales' => 0, 'earned' => 0, 'pending' => 0, 'paid' => 0, 'balance' => 0];
}

/** A creator as the admin sees them. */
function map_creator(array $r, ?array $stats = null): array {
  return [
    'id' => $r['id'], 'name' => $r['name'], 'email' => $r['email'], 'phone' => $r['phone'],
    'handle' => $r['handle'], 'audience' => $r['audience'], 'pitch' => $r['pitch'],
    'code' => $r['code'], 'link' => creator_link((string) $r['code']),
    'discountPct' => (int) $r['discount_pct'], 'commissionPct' => (int) $r['commission_pct'],
    'status' => $r['status'], 'payoutMethod' => $r['payout_method'], 'payoutDetails' => $r['payout_details'],
    'termsVersion' => (int) $r['terms_version'], 'termsSeen' => (int) $r['terms_seen'], 'termsNote' => $r['terms_note'],
    'clicks' => (int) $r['clicks'], 'createdAt' => (int) $r['created_at'],
    'lastLoginAt' => $r['last_login_at'] !== null ? (int) $r['last_login_at'] : null,
    'stats' => $stats ?? creator_empty_stats(),
  ];
}
function creators_all(): array {
  $stats = creator_stats();
  return array_map(fn($r) => map_creator($r, $stats[$r['id']] ?? null),
    db()->query("SELECT * FROM creators ORDER BY created_at DESC")->fetchAll());
}
function creator_detail(string $id): ?array {
  $r = creator_row($id);
  if (!$r) return null;
  $c = map_creator($r, creator_stats($id)[$id] ?? null);
  $c['orders'] = creator_orders($id, true);
  $c['payouts'] = creator_payouts($id);
  return $c;
}
/** The creator's orders. The creator sees no customer details, only the area. */
function creator_orders(string $id, bool $forAdmin = false, int $limit = 200): array {
  $st = db()->prepare("SELECT * FROM orders WHERE creator_id=? ORDER BY created_at DESC LIMIT $limit");
  $st->execute([$id]);
  return array_map(function ($r) use ($forAdmin) {
    $o = map_order($r);
    $row = ['id' => $o['id'], 'createdAt' => $o['createdAt'], 'status' => $o['status'],
      'amount' => $o['subtotal'] - $o['discount'], 'discount' => $o['discount'], 'commission' => $o['commission'],
      'items' => array_sum(array_map(fn($li) => (int) $li['qty'], $o['items']))];
    if ($forAdmin) $row['customer'] = $o['customer']['name'] ?? '';
    return $row;
  }, $st->fetchAll());
}
function creator_payouts(string $id): array {
  $st = db()->prepare("SELECT * FROM creator_payouts WHERE creator_id=? ORDER BY created_at DESC");
  $st->execute([$id]);
  return array_map(fn($p) => ['id' => $p['id'], 'amount' => (int) $p['amount'], 'note' => $p['note'], 'createdAt' => (int) $p['created_at']], $st->fetchAll());
}

/** A creator's code from their name: "Ayesha Khan" -> AYESHA5. Never one already taken. */
function creator_code_suggest(string $name, int $pct): string {
  $base = substr(code_normalize(preg_replace('/\s+.*/', '', trim($name)) ?? ''), 0, 10);
  if (strlen($base) < 3) $base = 'FUDGIO';
  $try = $base . $pct;
  for ($i = 0; discount_code_row($try); $i++) $try = $base . $pct . ($i < 8 ? chr(65 + $i) : random_int(10, 99));
  return $try;
}

/** Someone signing up on the creators page, or the admin adding a creator by hand ($byAdmin). */
function creator_signup(array $d, bool $byAdmin = false): array {
  $p = program_get();
  if (!$p['enabled'] && !$byAdmin) return ['error' => 'The creator program is not taking new sign-ups right now.'];
  $name = clean_text($d['name'] ?? '', 80);
  $email = strtolower(clean_text($d['email'] ?? '', 191));
  $phone = clean_text($d['phone'] ?? '', 30);
  $handle = clean_text($d['handle'] ?? '', 200);
  $audience = clean_text($d['audience'] ?? '', 60);
  $pitch = clean_text($d['pitch'] ?? '', 600);
  $pass = (string) ($d['password'] ?? '');
  if (strlen($name) < 2) return ['error' => 'Please enter your name.'];
  if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['error' => 'Please enter a valid email address.'];
  if (strlen(preg_replace('/\D/', '', $phone)) < 10) return ['error' => 'Please enter your phone number (for payouts).'];
  if ($handle === '') return ['error' => 'Tell us where your audience follows you (an Instagram, TikTok or YouTube link or handle).'];
  if (strlen($pass) < 8) return ['error' => 'Choose a password of at least 8 characters.'];
  if (empty($d['agree']) && !$byAdmin) return ['error' => 'Please accept the creator terms.'];
  if (creator_by_email($email)) return ['error' => 'There is already a creator account with this email. Sign in instead.'];

  $want = code_normalize($d['code'] ?? '');
  if ($want !== '') {
    if (strlen($want) < 4) return ['error' => 'Your code needs at least 4 letters or digits.'];
    if (discount_code_row($want)) return ['error' => "The code $want is taken — try another, or leave it empty and we will make one."];
  }
  $code = $want !== '' ? $want : creator_code_suggest($name, (int) $p['discountPct']);
  $status = ($p['autoApprove'] || $byAdmin) ? 'active' : 'pending';
  $id = gen_id(); $now = now_ms();
  db_tx(function () use ($id, $name, $email, $phone, $handle, $audience, $pitch, $pass, $code, $p, $status, $now) {
    db()->prepare("INSERT INTO creators (id,name,email,phone,handle,audience,pitch,code,discount_pct,commission_pct,status,password_hash,
        payout_method,payout_details,terms_version,terms_seen,terms_note,clicks,created_at,last_login_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NULL,NULL,1,1,NULL,0,?,?)")
      ->execute([$id, $name, $email, $phone, $handle, $audience, $pitch, $code, (int) $p['discountPct'], (int) $p['commissionPct'],
                 $status, password_hash($pass, PASSWORD_BCRYPT), $now, $now]);
    db()->prepare("INSERT INTO discount_codes (id,code,kind,value,min_subtotal,max_uses,uses,once_per_customer,expires_at,active,note,creator_id,created_at)
        VALUES (?,?,'percent',?,0,0,0,0,NULL,1,?,?,?)")
      ->execute([gen_id(), $code, (int) $p['discountPct'], 'Creator: ' . $name, $id, $now]);
  });
  if (!$byAdmin) creator_notify_owner($name, $email, $handle, $code, $status);
  creator_email($id, $status === 'active' ? 'Welcome to Fudgio Creators — your code is ' . $code : 'We received your Fudgio Creators application',
    $status === 'active'
      ? "Hi $name,\n\nYou are in! Your code is $code. Share it with your audience: they get {$p['discountPct']}% off their brownies, and you earn {$p['commissionPct']}% of every order placed with it.\n\nYour link: " . creator_link($code) . "\n\nSee your orders and earnings any time at " . creators_page_url() . "\n\n— Fudgio"
      : "Hi $name,\n\nThanks for applying to Fudgio Creators. We will look at your profile and email you as soon as your code ($code) is switched on.\n\n— Fudgio");
  return ['creator' => creator_row($id)];
}
function creators_page_url(): string { return rtrim((string) env('SITE_URL', 'https://fudgio.com'), '/') . '/creators'; }

/** Lets the owner know a new creator joined. */
function creator_notify_owner(string $name, string $email, string $handle, string $code, string $status): void {
  $list = preg_split('/[,;\s]+/', (string) env('ORDER_NOTIFY_TO', env('CONTACT_EMAIL', '')));
  $admin = rtrim((string) env('ADMIN_URL', 'https://admin.fudgio.com'), '/');
  foreach (array_filter($list, fn($a) => filter_var($a, FILTER_VALIDATE_EMAIL)) as $to)
    mail_later($to, "New creator: $name ($code)" . ($status === 'pending' ? ' — waiting for approval' : ''),
      "$name ($email) joined Fudgio Creators.\nWhere they post: $handle\nCode: $code\nStatus: $status\n\nManage creators: $admin", 'new creator');
}
/** Emails a creator, quietly logging a failure (the dashboard pop-up still tells them). */
function creator_email(string $id, string $subject, string $text): void {
  $c = creator_row($id);
  if (!$c || !filter_var($c['email'], FILTER_VALIDATE_EMAIL)) return;
  mail_later($c['email'], $subject, $text, "creator $id");
}

/** A fingerprint of the creator's password, kept in their session so a password change signs them out elsewhere. */
function creator_fp(array $r): string { return substr(hash('sha256', 'fudgio-creator|' . $r['password_hash']), 0, 24); }

function creator_login(string $email, string $pass): ?array {
  $r = creator_by_email($email);
  if (!$r || !$r['password_hash'] || !password_verify($pass, $r['password_hash'])) return null;
  db()->prepare("UPDATE creators SET last_login_at=? WHERE id=?")->execute([now_ms(), $r['id']]);
  return $r;
}

/** Everything the creator's own dashboard shows. */
function creator_dashboard(array $r): array {
  $stats = creator_stats($r['id'])[$r['id']] ?? creator_empty_stats();
  $p = program_get();
  return [
    'creator' => [
      'name' => $r['name'], 'email' => $r['email'], 'phone' => $r['phone'], 'handle' => $r['handle'],
      'code' => $r['code'], 'link' => creator_link((string) $r['code']), 'status' => $r['status'],
      'discountPct' => (int) $r['discount_pct'], 'commissionPct' => (int) $r['commission_pct'],
      'payoutMethod' => $r['payout_method'], 'payoutDetails' => $r['payout_details'],
      'termsVersion' => (int) $r['terms_version'], 'termsSeen' => (int) $r['terms_seen'], 'termsNote' => $r['terms_note'],
      'clicks' => (int) $r['clicks'], 'createdAt' => (int) $r['created_at'],
    ],
    'stats' => $stats, 'minPayout' => (int) $p['minPayout'],
    'orders' => creator_orders($r['id'], false, 50),
    'payouts' => creator_payouts($r['id']),
  ];
}

/** The creator changing their own payout details, phone or password. */
function creator_update_self(string $id, array $d): array {
  $r = creator_row($id);
  if (!$r) return ['error' => 'Not found'];
  $f = [];
  if (array_key_exists('payoutMethod', $d)) {
    $m = clean_text($d['payoutMethod'], 30);
    if (!in_array($m, ['', 'JazzCash', 'Easypaisa', 'Bank transfer'], true)) return ['error' => 'Choose JazzCash, Easypaisa or a bank transfer.'];
    $f['payout_method'] = $m ?: null;
  }
  if (array_key_exists('payoutDetails', $d)) $f['payout_details'] = clean_text($d['payoutDetails'], 200) ?: null;
  if (array_key_exists('phone', $d)) {
    $ph = clean_text($d['phone'], 30);
    if (strlen(preg_replace('/\D/', '', $ph)) < 10) return ['error' => 'Please enter a valid phone number.'];
    $f['phone'] = $ph;
  }
  if (array_key_exists('handle', $d)) $f['handle'] = clean_text($d['handle'], 200);
  if (!empty($d['newPassword'])) {
    if (!password_verify((string) ($d['password'] ?? ''), (string) $r['password_hash'])) return ['error' => 'Your current password is not right.'];
    if (strlen((string) $d['newPassword']) < 8) return ['error' => 'Choose a new password of at least 8 characters.'];
    $f['password_hash'] = password_hash((string) $d['newPassword'], PASSWORD_BCRYPT);
  }
  if ($f) {
    $sets = implode(',', array_map(fn($c) => "$c=?", array_keys($f)));
    db()->prepare("UPDATE creators SET $sets WHERE id=?")->execute([...array_values($f), $id]);
  }
  return ['creator' => creator_row($id)];
}

/**
 * The admin changing a creator. A change to their deal (status, discount or
 * commission) raises the terms version, which makes their dashboard show a
 * pop-up they must acknowledge, and emails them what changed.
 */
function creator_admin_update(string $id, array $d): array {
  $r = creator_row($id);
  if (!$r) return ['error' => 'Not found'];
  $f = []; $changes = [];
  if (array_key_exists('name', $d)) { $n = clean_text($d['name'], 80); if (strlen($n) < 2) return ['error' => 'Enter a name.']; $f['name'] = $n; }
  if (array_key_exists('email', $d)) {
    $e = strtolower(clean_text($d['email'], 191));
    if (!filter_var($e, FILTER_VALIDATE_EMAIL)) return ['error' => 'Enter a valid email.'];
    $o = creator_by_email($e);
    if ($o && $o['id'] !== $id) return ['error' => 'Another creator already uses that email.'];
    $f['email'] = $e;
  }
  if (array_key_exists('phone', $d)) $f['phone'] = clean_text($d['phone'], 30);
  if (array_key_exists('handle', $d)) $f['handle'] = clean_text($d['handle'], 200);
  if (array_key_exists('payoutMethod', $d)) $f['payout_method'] = clean_text($d['payoutMethod'], 30) ?: null;
  if (array_key_exists('payoutDetails', $d)) $f['payout_details'] = clean_text($d['payoutDetails'], 200) ?: null;
  if (array_key_exists('status', $d)) {
    $s = (string) $d['status'];
    if (!in_array($s, CREATOR_STATUSES, true)) return ['error' => 'Unknown status.'];
    if ($s !== $r['status']) {
      $f['status'] = $s;
      $changes[] = ['active' => 'Your creator code is now active — customers can use it.',
                    'paused' => 'Your creator code has been paused — it will not work at checkout until it is switched back on.',
                    'pending' => 'Your account is waiting for approval.',
                    'rejected' => 'Your creator application was not approved.'][$s];
    }
  }
  if (array_key_exists('discountPct', $d)) {
    $v = (int) $d['discountPct'];
    if ($v < 0 || $v > 90) return ['error' => 'The audience discount must be between 0% and 90%.'];
    if ($v !== (int) $r['discount_pct']) { $f['discount_pct'] = $v; $changes[] = "Your audience's discount is now $v% (was {$r['discount_pct']}%)."; }
  }
  if (array_key_exists('commissionPct', $d)) {
    $v = (int) $d['commissionPct'];
    if ($v < 0 || $v > 90) return ['error' => 'Your commission must be between 0% and 90%.'];
    if ($v !== (int) $r['commission_pct']) { $f['commission_pct'] = $v; $changes[] = "Your commission is now $v% of each order (was {$r['commission_pct']}%). Orders already placed keep the rate they were placed at."; }
  }
  if (array_key_exists('code', $d)) {
    $c = code_normalize($d['code']);
    if ($c !== $r['code']) {
      if (strlen($c) < 3) return ['error' => 'The code needs at least 3 letters or digits.'];
      if (discount_code_row($c)) return ['error' => "The code $c is already in use."];
      $f['code'] = $c; $changes[] = "Your code is now $c (the old code {$r['code']} no longer works). Your new link: " . creator_link($c);
    }
  }
  $message = clean_text($d['message'] ?? '', 600);
  if ($message !== '') $changes[] = $message;
  if (!$f && !$changes) return ['creator' => creator_detail($id)];

  if ($changes) {
    // Anything the creator should know about goes into the pop-up.
    $f['terms_version'] = (int) $r['terms_version'] + 1;
    $f['terms_note'] = implode("\n", $changes);
  }
  db_tx(function () use ($f, $id, $r) {
    if ($f) {
      $sets = implode(',', array_map(fn($c) => "$c=?", array_keys($f)));
      db()->prepare("UPDATE creators SET $sets WHERE id=?")->execute([...array_values($f), $id]);
    }
    // Keep the code row in step with the creator.
    $code = $f['code'] ?? $r['code'];
    $active = ($f['status'] ?? $r['status']) === 'active' ? 1 : 0;
    $pct = $f['discount_pct'] ?? (int) $r['discount_pct'];
    $st = db()->prepare("UPDATE discount_codes SET code=?, value=?, active=?, kind='percent' WHERE creator_id=?");
    $st->execute([$code, $pct, $active, $id]);
    if ($st->rowCount() === 0)
      db()->prepare("INSERT INTO discount_codes (id,code,kind,value,min_subtotal,max_uses,uses,once_per_customer,expires_at,active,note,creator_id,created_at)
        VALUES (?,?,'percent',?,0,0,0,0,NULL,?,?,?,?)")->execute([gen_id(), $code, $pct, $active, 'Creator: ' . $r['name'], $id, now_ms()]);
  });
  if ($changes) {
    $name = $f['name'] ?? $r['name'];
    creator_email($id, 'Your Fudgio Creators deal has changed',
      "Hi $name,\n\n" . implode("\n\n", $changes) . "\n\nSee your dashboard: " . creators_page_url() . "\n\n— Fudgio");
  }
  return ['creator' => creator_detail($id)];
}
function creator_ack(string $id): void {
  db()->prepare("UPDATE creators SET terms_seen = terms_version WHERE id=?")->execute([$id]);
}
function creator_delete(string $id): bool {
  if (!creator_row($id)) return false;
  db_tx(function () use ($id) {
    // The code stops working; past orders keep their code and commission for the books.
    db()->prepare("DELETE FROM discount_codes WHERE creator_id=?")->execute([$id]);
    db()->prepare("DELETE FROM creator_payouts WHERE creator_id=?")->execute([$id]);
    db()->prepare("DELETE FROM creators WHERE id=?")->execute([$id]);
  });
  return true;
}
function creator_payout_add(string $id, array $d): array {
  $r = creator_row($id);
  if (!$r) return ['error' => 'Not found'];
  $amount = (int) ($d['amount'] ?? 0);
  if ($amount < 1) return ['error' => 'Enter the amount you paid.'];
  $note = clean_text($d['note'] ?? '', 200);
  db()->prepare("INSERT INTO creator_payouts (id,creator_id,amount,note,created_at) VALUES (?,?,?,?,?)")
    ->execute([gen_id(), $id, $amount, $note, now_ms()]);
  creator_email($id, 'Fudgio paid you ' . money_text($amount),
    "Hi {$r['name']},\n\nWe have sent you " . money_text($amount) . ($note !== '' ? " ($note)" : '') . " for your Fudgio Creators earnings.\n\nSee your dashboard: " . creators_page_url() . "\n\n— Fudgio");
  return ['creator' => creator_detail($id)];
}
function creator_payout_delete(string $id, string $payoutId): bool {
  $st = db()->prepare("DELETE FROM creator_payouts WHERE id=? AND creator_id=?");
  $st->execute([$payoutId, $id]);
  return $st->rowCount() > 0;
}
/** The admin setting a new password for a creator who is locked out. */
function creator_set_password(string $id, string $pass): array {
  if (strlen($pass) < 8) return ['error' => 'Use at least 8 characters.'];
  if (!creator_row($id)) return ['error' => 'Not found'];
  db()->prepare("UPDATE creators SET password_hash=?, reset_hash=NULL, reset_expires=NULL WHERE id=?")->execute([password_hash($pass, PASSWORD_BCRYPT), $id]);
  return ['ok' => true];
}

/** "Forgot password": emails a one-hour link. Says nothing about whether the email exists. */
function creator_forgot(string $email): void {
  $r = creator_by_email($email);
  if (!$r) return;
  $token = bin2hex(random_bytes(24));
  db()->prepare("UPDATE creators SET reset_hash=?, reset_expires=? WHERE id=?")->execute([hash('sha256', $token), now_ms() + 3600000, $r['id']]);
  creator_email($r['id'], 'Reset your Fudgio Creators password',
    "Hi {$r['name']},\n\nUse this link within the next hour to choose a new password:\n" . creators_page_url() . "#reset=$token\n\nIf you did not ask for this, ignore this email.\n\n— Fudgio");
}
function creator_reset(string $token, string $pass): array {
  if (strlen($pass) < 8) return ['error' => 'Choose a password of at least 8 characters.'];
  if (!preg_match('/^[a-f0-9]{48}$/', $token)) return ['error' => 'That reset link is not valid. Ask for a new one.'];
  $st = db()->prepare("SELECT * FROM creators WHERE reset_hash=? LIMIT 1");
  $st->execute([hash('sha256', $token)]);
  $r = $st->fetch(); $st->closeCursor();
  if (!$r || (int) $r['reset_expires'] < now_ms()) return ['error' => 'That reset link has expired. Ask for a new one.'];
  db()->prepare("UPDATE creators SET password_hash=?, reset_hash=NULL, reset_expires=NULL WHERE id=?")->execute([password_hash($pass, PASSWORD_BCRYPT), $r['id']]);
  return ['creator' => creator_row($r['id'])];
}

/** Counts a visit that arrived through a creator's link (at most once a day per visitor address). */
function creator_click(string $code, string $ip): ?array {
  $row = discount_code_row($code);
  if (!$row || !(int) $row['active']) return null;
  if ($row['creator_id'] && $ip !== '') {
    $bucket = 'refclick:' . $row['code'] . ':' . $ip;
    if (rate_count($bucket, 86400000) === 0) {
      rate_hit($bucket, $ip);
      db()->prepare("UPDATE creators SET clicks = clicks + 1 WHERE id=?")->execute([$row['creator_id']]);
    }
  }
  return discount_public($row);
}

/** Admin overview numbers for the Creators screen. */
function creators_summary(): array {
  $all = creators_all();
  $s = ['creators' => count($all), 'active' => 0, 'pending' => 0, 'orders' => 0, 'sales' => 0, 'earned' => 0, 'owed' => 0, 'pendingCommission' => 0, 'paid' => 0, 'clicks' => 0];
  foreach ($all as $c) {
    if ($c['status'] === 'active') $s['active']++;
    if ($c['status'] === 'pending') $s['pending']++;
    $s['orders'] += $c['stats']['orders']; $s['sales'] += $c['stats']['sales'];
    $s['earned'] += $c['stats']['earned']; $s['owed'] += max(0, $c['stats']['balance']);
    $s['pendingCommission'] += $c['stats']['pending']; $s['paid'] += $c['stats']['paid']; $s['clicks'] += $c['clicks'];
  }
  return ['summary' => $s, 'creators' => $all, 'program' => program_get()];
}

/* ---------------- contact-page messages ---------------- */

const MESSAGE_TOPICS = ['Order question', 'Bulk or party order', 'Feedback', 'Creators', 'Something else'];

/** A message from the contact page: saved for the admin and emailed to the owner. */
function message_create(array $d): array {
  $name = clean_text($d['name'] ?? '', 120);
  $email = strtolower(clean_text($d['email'] ?? '', 191));
  $phone = clean_text($d['phone'] ?? '', 40);
  $topic = in_array($d['topic'] ?? '', MESSAGE_TOPICS, true) ? $d['topic'] : 'Something else';
  $body = clean_text($d['message'] ?? '', 3000);
  if ($name === '' || $body === '') return ['error' => 'Please add your name and a message.'];
  if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['error' => 'Please enter a valid email so we can reply.'];
  $id = gen_id();
  db()->prepare("INSERT INTO messages (id,name,email,phone,topic,body,handled,created_at) VALUES (?,?,?,?,?,?,0,?)")
    ->execute([$id, $name, $email, $phone, $topic, $body, now_ms()]);
  // Keep a year of messages; the occasional request tidies up.
  if (mt_rand(1, 200) === 1) db()->prepare("DELETE FROM messages WHERE created_at < ?")->execute([now_ms() - 365 * 86400000]);
  $admin = rtrim((string) env('ADMIN_URL', 'https://admin.fudgio.com'), '/');
  $list = preg_split('/[,;\s]+/', (string) env('ORDER_NOTIFY_TO', env('CONTACT_EMAIL', '')));
  foreach (array_filter($list, fn($a) => filter_var($a, FILTER_VALIDATE_EMAIL)) as $to)
    mail_later($to, "Fudgio message: $topic — $name",
      "$name wrote from the contact page.\n\nTopic: $topic\nEmail: $email" . ($phone !== '' ? "\nPhone: $phone" : '') . "\n\n$body\n\nReply to them at $email, or see all messages in the admin: $admin", 'contact');
  return ['ok' => true];
}
function messages_all(): array {
  $rows = db()->query("SELECT * FROM messages ORDER BY created_at DESC LIMIT 500")->fetchAll();
  return array_map(fn($r) => ['id' => $r['id'], 'name' => $r['name'], 'email' => $r['email'], 'phone' => $r['phone'], 'topic' => $r['topic'],
    'body' => $r['body'], 'handled' => (bool) $r['handled'], 'createdAt' => (int) $r['created_at']], $rows);
}
function message_set_handled(string $id, bool $handled): bool {
  $st = db()->prepare("UPDATE messages SET handled=? WHERE id=?");
  $st->execute([$handled ? 1 : 0, $id]);
  return $st->rowCount() > 0;
}
function message_delete(string $id): bool {
  $st = db()->prepare("DELETE FROM messages WHERE id=?");
  $st->execute([$id]);
  return $st->rowCount() > 0;
}
