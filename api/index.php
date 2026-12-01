<?php
// Fudgio API front-controller. All /api/* requests route here (see .htaccess).
declare(strict_types=1);
require_once __DIR__ . '/db.php';

ini_set('session.cookie_lifetime', (string)(60*60*24*30));
ini_set('session.gc_maxlifetime', (string)(60*60*24*30));
$https = (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off')
      || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_set_cookie_params(['lifetime'=>60*60*24*30,'path'=>'/','httponly'=>true,'secure'=>$https,'samesite'=>'Lax']);
// The PHP session is only for signed-in customers. Starting it on every
// request wrote a session file for each anonymous visitor and locked it, which
// made a page's parallel API calls queue behind each other. Now it starts only
// when a request actually needs it.
function session_on(): void { if (session_status() === PHP_SESSION_NONE) session_start(); }

header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Cache-Control: no-store');
header_remove('X-Powered-By');
// CORS so the admin subdomain (admin.fudgio.com) can call this API.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (preg_match('#^https?://([a-z0-9-]+\.)?fudgio\.com$#i', $origin) || $origin==='') {
  if ($origin) header("Access-Control-Allow-Origin: $origin");
  header('Access-Control-Allow-Credentials: true');
}
header('Access-Control-Allow-Headers: Content-Type, x-admin-token');
header('Access-Control-Allow-Methods: GET, POST, PATCH, PUT, DELETE, OPTIONS');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }

// Read the JSON body, refusing anything oversized so a huge POST can't be used
// to exhaust memory. Admin image uploads pass a larger limit explicitly.
function body(int $maxBytes = 262144): array {
  $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
  if ($raw === false) return [];
  if (strlen($raw) > $maxBytes) err('Request too large.', 413);
  $j = json_decode($raw, true, 32);
  return is_array($j) ? $j : [];
}
function out($d, int $code=200){ http_response_code($code); echo json_encode($d); exit; }
function err(string $m, int $code=400){ out(['error'=>$m], $code); }
// Simple per-IP throttle for an endpoint. Returns nothing; exits on limit.
function throttle(string $bucket, int $max, int $windowMs){
  $ip = client_ip(); if ($ip === '') return;
  if (rate_count($bucket.':'.$ip, $windowMs) >= $max) err('Too many requests. Please slow down and try again shortly.', 429);
  rate_hit($bucket.':'.$ip, $ip);
}
/** Whether an address is in one of Cloudflare's published ranges. */
function from_cloudflare(string $ip): bool {
  static $ranges = ['173.245.48.0/20','103.21.244.0/22','103.22.200.0/22','103.31.4.0/22','141.101.64.0/18',
    '108.162.192.0/18','190.93.240.0/20','188.114.96.0/20','197.234.240.0/22','198.41.128.0/17','162.158.0.0/15',
    '104.16.0.0/13','104.24.0.0/14','172.64.0.0/13','131.0.72.0/22','2400:cb00::/32','2606:4700::/32',
    '2803:f800::/32','2405:b500::/32','2405:8100::/32','2a06:98c0::/29','2c0f:f248::/32'];
  $bin = @inet_pton($ip); if ($bin === false) return false;
  foreach ($ranges as $r) {
    [$net, $bits] = explode('/', $r); $nb = inet_pton($net);
    if (strlen($nb) !== strlen($bin)) continue;
    $bytes = intdiv((int)$bits, 8); $rem = (int)$bits % 8;
    if (substr($bin, 0, $bytes) !== substr($nb, 0, $bytes)) continue;
    if ($rem && ((ord($bin[$bytes]) ^ ord($nb[$bytes])) & (0xFF << (8 - $rem)) & 0xFF)) continue;
    return true;
  }
  return false;
}
/**
 * The visitor's address for rate limits and analytics. Behind Cloudflare the
 * real one is in CF-Connecting-IP (trusted only when the request truly comes
 * from Cloudflare). Otherwise the first X-Forwarded-For entry is used, as
 * before: a proxy in front of the host may put the real address there, and
 * guessing wrong would lump every customer under one address.
 */
function client_ip(){
  $remote = $_SERVER['REMOTE_ADDR'] ?? '';
  $cf = trim($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
  if ($cf !== '' && from_cloudflare($remote) && filter_var($cf, FILTER_VALIDATE_IP)) return $cf;
  $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $remote;
  return trim(explode(',', $ip)[0]);
}
/**
 * The address for the admin IP lock, where being fooled matters: anyone can
 * send an X-Forwarded-For header, so it is only believed when the connection
 * itself comes from a private network (a proxy inside the host) or Cloudflare.
 */
function client_ip_strict(): string {
  $remote = $_SERVER['REMOTE_ADDR'] ?? '';
  if (from_cloudflare($remote)) { $cf = trim($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''); return filter_var($cf, FILTER_VALIDATE_IP) ? $cf : $remote; }
  if (!filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
    $hops = array_values(array_filter(array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))));
    $last = end($hops);   // added by the proxy we trust, not by the visitor
    if ($last && filter_var($last, FILTER_VALIDATE_IP)) return $last;
  }
  return $remote;
}
function ip_allowed(){ $allow = env('ADMIN_ALLOW_IP'); if(!$allow) return true; $ip=client_ip_strict(); foreach(explode(',',$allow) as $a){ if(trim($a)!=='' && trim($a)===$ip) return true; } return false; }
/**
 * The admin token from the x-admin-token header. Only the diagnostics pages,
 * which the owner opens by hand in a browser, also take ?token= — anywhere
 * else a password in the URL would end up in logs and browser history.
 */
function admin_token(): string {
  $h = (string)($_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '');
  if ($h !== '') return $h;
  return (($GLOBALS['seg'][0] ?? '') === 'diag') ? (string)($_GET['token'] ?? '') : '';
}
/**
 * Lets the request through only for a signed-in admin who may use $perm
 * ('owner' for things only the owner can do; '' for any signed-in admin).
 * Returns that admin's account.
 */
function require_admin(string $perm=''): array {
  if(!ip_allowed()) err('Forbidden: this device is not allowed to access the admin.',403);
  $a = admin_from_token(admin_token());
  if(!$a) err('Unauthorized.',401);
  if($perm!=='' && !admin_can($a, $perm)) err('Your account is not allowed to do that. Ask the owner for access.',403);
  return $a;
}
function current_user(): ?array {
  if (session_status() === PHP_SESSION_NONE) {
    if (empty($_COOKIE[session_name()])) return null;   // never signed in: no session to read
    session_on();
  }
  return isset($_SESSION['uid']) ? user_by_id($_SESSION['uid']) : null;
}
/** Sends a public JSON answer that browsers may reuse for a few seconds. */
function out_cacheable(string $json, int $seconds): void {
  header('Cache-Control: public, max-age=' . $seconds);
  header('Vary: X-Admin-Token');
  echo $json; exit;
}
/** An order as its customer may see it: without what the creator earns on it. */
function order_public(array $o): array { unset($o['commission'], $o['creatorId']); return $o; }
/** The creator signed in on this browser, if any. A password change elsewhere signs them out. */
function current_creator(): ?array {
  if (session_status() === PHP_SESSION_NONE) {
    if (empty($_COOKIE[session_name()])) return null;
    session_on();
  }
  if (empty($_SESSION['cid'])) return null;
  $r = creator_row((string)$_SESSION['cid']);
  if (!$r || !hash_equals(creator_fp($r), (string)($_SESSION['cfp'] ?? ''))) { unset($_SESSION['cid'], $_SESSION['cfp']); return null; }
  return $r;
}
function creator_session(array $r): void {
  session_on(); session_regenerate_id(true);
  $_SESSION['cid'] = $r['id']; $_SESSION['cfp'] = creator_fp($r);
}
function public_user(?array $u): ?array { return $u ? ['id'=>$u['id'],'name'=>$u['name'],'email'=>$u['email'],'phone'=>$u['phone'],'avatarUrl'=>$u['avatarUrl']??null,'city'=>$u['city'],'address'=>$u['address'],'orders'=>$u['orders'],'totalSpent'=>$u['totalSpent']] : null; }

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$path = preg_replace('#^.*/api/?#', '', $path);        // strip everything up to /api/
$path = trim($path, '/');
$seg = $path === '' ? [] : explode('/', $path);

try {
  // ---- health ----
  if ($path==='health' || $path==='healthz') {
    $envPath = dirname(__DIR__).'/.env';
    // If the database cannot be reached at all (a stopped Cloud SQL instance,
    // say), say so plainly instead of a bare "Server error".
    // Server paths, settings and raw errors help an attacker, so the public
    // answer only says whether it works; add ?token=<admin password> for detail.
    $owner = false;
    $t = (string)($_GET['token'] ?? ($_SERVER['HTTP_X_ADMIN_TOKEN'] ?? ''));
    if ($t !== '' && cfg()['adminToken'] !== '' && hash_equals(cfg()['adminToken'], $t)) $owner = true;
    try { $driver = db_driver(); }
    catch (Throwable $e) {
      $r = ['ok'=>false, 'database'=>env('DATABASE_URL') ? 'pgsql' : (env('DB_HOST') ? 'mysql' : 'sqlite'),
        'dbError'=>'Cannot connect to the database.', 'time'=>date('c')];
      if ($owner) { $r['dbError'] = 'Cannot connect: ' . $e->getMessage(); $r['pdoDrivers'] = PDO::getAvailableDrivers(); }
      out($r, 503);
    }
    $r = ['ok'=>true, 'driver'=>$driver, 'time'=>date('c'),
      'envExpectedAt'=>$envPath, 'envFileFound'=>is_file($envPath), 'dbHostSet'=>(bool)env('DB_HOST'),
      'databaseUrlSet'=>(bool)env('DATABASE_URL'), 'pdoDrivers'=>PDO::getAvailableDrivers()];
    try {
      $r['orders'] = (int) db()->query("SELECT COUNT(*) c FROM orders")->fetch()['c'];
      $r['products'] = (int) db()->query("SELECT COUNT(*) c FROM products")->fetch()['c'];
      $r['visits'] = (int) db()->query("SELECT COUNT(*) c FROM visits")->fetch()['c'];
    } catch (Throwable $e) { $r['dbError'] = $e->getMessage(); }
    if (!$owner) out(['ok'=>!isset($r['dbError']), 'driver'=>$driver, 'time'=>$r['time'], 'products'=>$r['products'] ?? null, 'hint'=>'Add ?token=<admin password> for details.']);
    if (db_driver()==='sqlite') {
      $p = $GLOBALS['__fudgio_sqlite'] ?? '';
      $r['sqlitePath'] = $p; $r['sqliteExists'] = $p && is_file($p);
      $r['sqliteSizeBytes'] = ($p && is_file($p)) ? filesize($p) : 0;
    }
    out($r);
  }
  if ($path==='config') out(['statuses'=>['Pending','Confirmed','Baking','Out for Delivery','Delivered','Cancelled'],'currency'=>cfg()['currency']]);

  // Public: everything the storefront needs to render correct totals.
  // The delivery fee and free-delivery threshold live in the admin, and
  // order_create() charges from those values — so the shop has to read them
  // from here rather than hardcode a copy, or the cart would quote one total
  // and the customer be charged another.
  if (($path==='announcement' || $path==='storefront') && $method==='GET') {
    if (($hit = resp_cache_get('storefront', 10)) !== null) out_cacheable($hit, 10);
    $s = settings_get();
    $json = json_encode([
      'announcement'     => $s['announcement'] ?? '',
      'storeOpen'        => (bool)($s['storeOpen'] ?? true),
      'deliveryFee'      => (int)($s['deliveryFee'] ?? cfg()['deliveryFee']),
      'freeDeliveryOver' => (int)($s['freeDeliveryOver'] ?? cfg()['freeDeliveryOver']),
      'currency'         => cfg()['currency'],
      // Tells the checkout whether to show the SMS verification step.
      'smsVerification'  => sms_ready(),
    ]);
    resp_cache_put('storefront', $json);
    out_cacheable($json, 10);
  }

  // Public: record a page visit (fire-and-forget from the storefront).
  if ($path==='visit' && $method==='POST') {
    // Cheap flood guard so nobody can inflate the analytics table.
    $vip = client_ip();
    if ($vip !== '' && visits_from_ip($vip) >= 200) out(['ok'=>true]);
    $b = body(8192);
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    record_visit($b['page'] ?? '/', $b['visitor'] ?? '', client_ip(), $_SERVER['HTTP_REFERER'] ?? '', $ua);
    session_touch($b, $ua, true);
    out(['ok'=>true]);
  }
  // Public: "still on the page" every 30 seconds from a visible tab, and the
  // cart whenever it changes. One UPDATE of an existing session, nothing else.
  if ($path==='ping' && $method==='POST') {
    session_touch(body(8192), (string)($_SERVER['HTTP_USER_AGENT'] ?? ''), false);
    http_response_code(204); exit;
  }

  // ---- mail diagnostics (admin only) ----
  // /api/diag/mail?token=<admin password>&to=you@example.com
  // Reports what the mail settings look like and the real error from every
  // delivery attempt, so a failing code send can be fixed instead of guessed at.
  if ($seg[0]==='diag' && ($seg[1]??'')==='mail') {
    require_admin('owner');
    $c = smtp_config();
    $r = [
      'smtpHost'    => $c['host'] ?: '(not set)',
      'smtpPort'    => $c['port'],
      'smtpSecure'  => $c['secure'],
      'smtpUser'    => $c['user'] ?: '(not set)',
      'smtpFrom'    => $c['from'] ?: '(not set)',
      'passwordSet' => $c['pass'] !== '',      // never echo the password itself
      'passwordLen' => strlen($c['pass']),
      'smtpReady'   => smtp_ready(),
      'envLocalFound' => is_file(dirname(__DIR__).'/.env.local'),
      'phpMailAvailable' => function_exists('mail'),
      'opensslLoaded'    => extension_loaded('openssl'),
      'socketsAllowed'   => function_exists('stream_socket_client'),
    ];
    // Can we even open a socket to the mail server on each port?
    foreach ([587, 465, 25] as $port) {
      $t0 = microtime(true);
      $fp = @stream_socket_client(($port===465?'ssl://':'').($c['host']?:'localhost').':'.$port, $e1, $e2, 8);
      $r['reach'][$port] = $fp ? 'open in '.round((microtime(true)-$t0)*1000).'ms' : "blocked ($e2)";
      if ($fp) fclose($fp);
    }
    $to = trim($_GET['to'] ?? '');
    if ($to !== '' && filter_var($to, FILTER_VALIDATE_EMAIL)) {
      [$ok, $err] = send_mail($to, 'Fudgio test email', "If you are reading this, sending works.\n\n- Fudgio");
      $r['testSendTo'] = $to;
      $r['testSendOk'] = $ok;
      $r['testSendError'] = $ok ? '' : $err;
    } else {
      $r['hint'] = 'Add &to=your@email.com to actually send a test message.';
    }
    out($r);
  }

  // ---- CAPTCHA (checkout) ----
  // Issues a one-shot image challenge. The answer never leaves the server —
  // only a hash of it is stored — so there is nothing here to read back.
  if ($path==='captcha' && $method==='GET') {
    $r = captcha_create(client_ip());
    if (isset($r['error'])) err($r['error'], 429);
    if ($r['image'] === '') err('Verification is unavailable right now. Please try again later.', 503);
    out(['id'=>$r['id'], 'image'=>$r['image']]);
  }

  // ---- SMS diagnostics (admin only) ----
  // /api/diag/sms?token=<admin password>&to=03001234567
  // Reports the gateway settings and the real error from a send attempt, so a
  // misconfigured provider can be fixed rather than guessed at. Never echoes
  // the API key or auth token.
  if ($seg[0]==='diag' && ($seg[1]??'')==='sms') {
    require_admin('owner');
    $c = sms_config();
    $r = [
      'provider'      => $c['provider'] ?: '(not set — phone verification is off)',
      'smsReady'      => sms_ready(),
      'from'          => $c['from'] ?: '(not set)',
      'urlTemplateSet'=> $c['url'] !== '',
      'method'        => $c['method'],
      'twilioSidSet'  => $c['sid'] !== '',
      'twilioTokenSet'=> $c['token'] !== '',
      'successNeedle' => $c['okText'] ?: '(any HTTP 2xx counts as sent)',
      'envLocalFound' => is_file(dirname(__DIR__).'/.env.local'),
      'curlAvailable' => function_exists('curl_init'),
    ];
    $to = trim($_GET['to'] ?? '');
    if ($to !== '') {
      $e164 = sms_normalise($to);
      $r['normalised'] = $e164 ?: '(not a valid Pakistani mobile number)';
      if ($e164 !== '') {
        [$ok, $err] = sms_send($e164, 'Fudgio test message. If you are reading this, SMS sending works.');
        $r['testSendOk'] = $ok;
        $r['testSendError'] = $ok ? '' : $err;
      }
    } else {
      $r['hint'] = 'Add &to=03001234567 to actually send a test message.';
    }
    out($r);
  }

  // ---- phone verification (checkout) ----
  if ($seg[0]==='verify' && ($seg[1]??'')==='phone') {
    $action = $seg[2] ?? '';
    if ($action==='send' && $method==='POST') {
      $b = body();
      // Sending an SMS costs money, so this endpoint is the one worth abusing.
      // The CAPTCHA is spent here rather than at order time.
      $cap = captcha_check((string)($b['captchaId'] ?? ''), (string)($b['captchaAnswer'] ?? ''));
      if (isset($cap['error'])) err($cap['error']);
      throttle('smssend', 25, 3600000);
      $r = phone_otp_send((string)($b['phone'] ?? ''), client_ip());
      if (isset($r['error'])) err($r['error']);
      // SMS gateway failed: the number is let through on the security image alone.
      out(!empty($r['verified']) ? ['ok'=>true,'sent'=>false,'verified'=>true] : ['ok'=>true,'sent'=>true]);
    }
    if ($action==='check' && $method==='POST') {
      $b = body();
      $ip = client_ip();
      if ($ip !== '' && rate_count('smscheck:'.$ip, 900000) >= 30) err('Too many attempts. Please try again later.', 429);
      if ($ip !== '') rate_hit('smscheck:'.$ip, $ip);
      $r = phone_otp_check((string)($b['phone'] ?? ''), (string)($b['code'] ?? ''));
      isset($r['error']) ? err($r['error']) : out(['ok'=>true,'verified'=>true]);
    }
    err('Not found',404);
  }

  // ---- products ----
  if ($seg[0]==='products') {
    if (count($seg)===1 && $method==='GET') {
      // The admin asks for ?all=1 with its token and gets hidden products too,
      // photos included, never cached. Everyone else gets the shared, briefly
      // cached storefront list.
      $tok = (string)($_SERVER['HTTP_X_ADMIN_TOKEN']??'');
      if ($tok !== '' || isset($_GET['all'])) { $a=admin_from_token($tok); if ($a && admin_can($a,'products')) out(products_all(true)); }
      if (($hit = resp_cache_get('products', 10)) !== null) out_cacheable($hit, 10);
      $json = json_encode(products_public());
      resp_cache_put('products', $json);
      out_cacheable($json, 10);
    }
    if (count($seg)===1 && $method==='POST') { require_admin('products'); out(product_create(body()), 201); }
    $pid = $seg[1] ?? '';
    if (count($seg)===2 && $method==='GET') { $p=product_get($pid); $p?out(product_public($p)):err('Not found',404); }
    // A product photo as an image file. Its URL carries a version, so it can be
    // cached for a year: a new photo gets a new URL.
    if (count($seg)===3 && $seg[2]==='image' && $method==='GET') {
      $img = product_photo($pid);
      if (!$img) err('Not found', 404);
      header('Content-Type: ' . $img[0]);
      header('Content-Length: ' . strlen($img[1]));
      header('Cache-Control: ' . (isset($_GET['v']) ? 'public, max-age=31536000, immutable' : 'public, max-age=300'));
      echo $img[1]; exit;
    }
    if (count($seg)===2 && $method==='PATCH') { require_admin('products'); $p=product_update($pid, body()); $p?out($p):err('Not found',404); }
    if (count($seg)===2 && $method==='DELETE') { require_admin('products'); product_delete($pid)?out(['ok'=>true]):err('Not found',404); }
    if (($seg[2]??'')==='image') {
      require_admin('products');
      if ($method==='PUT'){
        $img=body(8000000)['imageUrl']??'';
        if(!is_string($img)||$img==='') err('No image.');
        if(strlen($img)>6000000) err('Image too large.');
        if(!preg_match('#^data:image/(png|jpe?g|webp|gif);base64,[A-Za-z0-9+/=\s]+$#', $img)) err('Unsupported image format.');
        out(product_update($pid,['imageUrl'=>$img]));
      }
      if ($method==='DELETE'){ out(product_update($pid,['imageUrl'=>null])); }
    }
    err('Not found',404);
  }

  // ---- orders (customer create + admin) ----
  if ($seg[0]==='orders') {
    if (count($seg)===1 && $method==='POST') {
      // Flood guard only. Real customers retry after validation errors, and
      // whole neighbourhoods share one carrier IP, so keep this well above the
      // per-email and per-phone rules that do the actual work.
      throttle('orderpost', 60, 3600000);
      $b=body(); $u=current_user();
      $cust=$b['customer']??[]; if($u && empty($cust['email'])) $cust['email']=$u['email'];
      // Two ways to prove a real person is ordering, depending on what the shop
      // is configured for. With an SMS gateway the phone number is confirmed by
      // code, which is the stronger check and also gives a reachable number for
      // a COD delivery. Without one, fall back to the image CAPTCHA so the shop
      // still takes orders rather than refusing everyone.
      if (sms_ready()) {
        if (!phone_is_verified((string)($cust['phone'] ?? '')))
          err('Please verify your phone number before placing the order.');
      } else {
        $cap = captcha_check((string)($b['captchaId'] ?? ''), (string)($b['captchaAnswer'] ?? ''));
        if (isset($cap['error'])) err($cap['error']);
      }
      $r=order_create($b['items']??[], $cust, $u['id']??null, (string)($b['orderKey'] ?? ''), (string)($b['coupon'] ?? ''));
      if (isset($r['error'])) out(['error'=>$r['error']] + (isset($r['field']) ? ['field'=>$r['field']] : []), 400);
      // Single-use: the same confirmed number cannot be replayed for a second
      // order without asking for a new code.
      if (sms_ready()) phone_otp_consume((string)($cust['phone'] ?? ''));

      // Answer the customer first, then send the owner's alert email, so the
      // shopper is never left watching a spinner while we talk to an SMTP
      // server. Content-Length plus Connection: close lets the browser treat
      // the response as finished even where the request cannot be formally
      // detached, and ignore_user_abort keeps the email going once it has.
      $payload = json_encode(['order'=>order_public($r['order'])]);
      http_response_code(201);
      ignore_user_abort(true);
      header('Content-Length: ' . strlen($payload));
      header('Connection: close');
      echo $payload;

      if (function_exists('fastcgi_finish_request'))      fastcgi_finish_request();   // php-fpm
      elseif (function_exists('litespeed_finish_request')) litespeed_finish_request(); // LiteSpeed
      else { while (ob_get_level() > 0) @ob_end_flush(); @flush(); }

      if (empty($r['repeat'])) { session_order((string)($b['sid'] ?? ''), $r['order']['id']); notify_order($r['order']); }
      exit;
    }
    require_admin('orders');
    if (count($seg)===1 && $method==='GET') out(orders_all());
    // The admin's new-order check asks this every 20 seconds and only reloads
    // the full list when it changes.
    if (count($seg)===2 && $seg[1]==='summary' && $method==='GET') out(orders_signature());
    $oid=$seg[1]??'';
    if (count($seg)===2 && $method==='GET'){ $o=order_get($oid); $o?out($o):err('Not found',404); }
    if (count($seg)===2 && $method==='PATCH'){ $r=order_update_status($oid, body()['status']??''); isset($r['error'])?err($r['error']):out($r['order']); }
    if (count($seg)===2 && $method==='DELETE'){ require_admin('orders_delete'); out(['ok'=>order_delete($oid)]); }
    err('Not found',404);
  }

  // ---- track (public: order id + phone) ----
  if ($path==='track' && $method==='POST') {
    throttle('track', 30, 900000);   // stops order-number/phone guessing
    $b=body(); $o=order_get(trim($b['orderId']??''));
    if(!$o || preg_replace('/\D/','',$o['customer']['phone']??'') !== preg_replace('/\D/','',$b['phone']??'')) err('No order found with that number and phone.',404);
    out(order_public($o));
  }

  // ---- auth ----
  if ($seg[0]==='auth') {
    $action=$seg[1]??'';
    if ($action==='register' && $method==='POST') {
      throttle('register', 8, 3600000);
      $b=body(); $name=trim($b['name']??''); $email=strtolower(trim($b['email']??'')); $pass=$b['password']??'';
      if(!$name||!$email||!$pass) err('Name, email and password are required.');
      if(!filter_var($email,FILTER_VALIDATE_EMAIL)) err('Please enter a valid email.');
      if(strlen($pass)<6) err('Password must be at least 6 characters.');
      if(user_row_by_email($email)) err('An account with this email already exists.');
      $u=user_create(['name'=>$name,'email'=>$email,'phone'=>$b['phone']??null,'passwordHash'=>password_hash($pass,PASSWORD_BCRYPT)]);
      session_on(); session_regenerate_id(true);
      $_SESSION['uid']=$u['id']; out(['user'=>public_user($u)],201);
    }
    if ($action==='login' && $method==='POST') {
      throttle('signin', 15, 900000);   // brute-force protection
      $b=body(); $row=user_row_by_email(strtolower(trim($b['email']??'')));
      if(!$row || !$row['password_hash'] || !password_verify($b['password']??'', $row['password_hash'])) err('Invalid email or password.');
      session_on(); session_regenerate_id(true);
      $_SESSION['uid']=$row['id']; user_update($row['id'],['last_login_at'=>now_ms()]); out(['user'=>public_user(user_by_id($row['id']))]);
    }
    if ($action==='logout' && $method==='POST'){ session_on(); $_SESSION=[]; session_destroy(); out(['ok'=>true]); }
    err('Not found',404);
  }

  // ---- me ----
  if ($path==='me') {
    if ($method==='GET') out(['user'=>public_user(current_user())]);
    if ($method==='PATCH'){ $u=current_user(); if(!$u) err('Not signed in.',401); $b=body();
      user_update($u['id'], array_filter(['name'=>$b['name']??null,'phone'=>$b['phone']??null,'city'=>$b['city']??null,'address'=>$b['address']??null], fn($v)=>$v!==null));
      out(['user'=>public_user(user_by_id($u['id']))]); }
  }
  if ($path==='my/orders'){ $u=current_user(); if(!$u) err('Not signed in.',401); out(array_map('order_public', orders_all($u['id']))); }

  // ---- contact page ----
  if ($path==='contact' && $method==='POST') {
    $b = body(16384);
    if (!empty($b['website'])) out(['ok'=>true]);   // a hidden field only bots fill in
    throttle('contact', 6, 3600000);
    $r = message_create($b);
    isset($r['error']) ? err($r['error']) : out($r);
  }
  // ---- admin: contact messages ----
  if ($seg[0]==='messages') {
    require_admin('customers');
    $mid = $seg[1] ?? '';
    if ($mid==='' && $method==='GET') out(messages_all());
    if ($mid!=='' && $method==='PATCH') { message_set_handled($mid, !empty(body()['handled'])) ? out(['ok'=>true]) : err('Not found',404); }
    if ($mid!=='' && $method==='DELETE') { message_delete($mid) ? out(['ok'=>true]) : err('Not found',404); }
    err('Not found',404);
  }

  // ---- discount codes (public preview; the order is what really checks) ----
  if ($path==='coupon/check' && $method==='POST') {
    throttle('coupon', 40, 900000);   // stops anyone guessing codes by the thousand
    $b = body(4096);
    $v = discount_validate((string)($b['code'] ?? ''), max(0, (int)($b['subtotal'] ?? 0)));
    if (isset($v['error']) && !isset($v['minSubtotal'])) err($v['error']);
    // Below the minimum the code is still real: say what it does and what it needs.
    $row = $v['row'] ?? discount_code_row((string)($b['code'] ?? ''));
    out(discount_public($row) + ['discount'=>$v['discount'] ?? 0, 'freeShip'=>$v['freeShip'] ?? false, 'note'=>$v['error'] ?? '']);
  }
  // A visit through a creator's link (?ref=CODE): counts the click, returns the code to apply.
  if ($path==='ref' && $method==='POST') {
    throttle('ref', 60, 3600000);
    $info = creator_click((string)(body(1024)['code'] ?? ''), client_ip());
    $info ? out($info) : err('That link has expired.', 404);
  }

  // ---- creator program (the creators page) ----
  if ($seg[0]==='creator') {
    $action = $seg[1] ?? '';
    if ($action==='program' && $method==='GET') {
      $p = program_get();
      out(['enabled'=>$p['enabled'], 'discountPct'=>$p['discountPct'], 'commissionPct'=>$p['commissionPct'], 'minPayout'=>$p['minPayout'], 'currency'=>cfg()['currency']]);
    }
    if ($action==='signup' && $method==='POST') {
      $b = body(16384);
      $cap = captcha_check((string)($b['captchaId'] ?? ''), (string)($b['captchaAnswer'] ?? ''));
      if (isset($cap['error'])) out(['error'=>$cap['error'], 'field'=>'captcha'], 400);
      throttle('creatorsignup', 6, 3600000);
      $r = creator_signup($b);
      if (isset($r['error'])) err($r['error']);
      creator_session($r['creator']);
      out(creator_dashboard($r['creator']), 201);
    }
    if ($action==='login' && $method==='POST') {
      throttle('creatorlogin', 15, 900000);
      $b = body(4096);
      $r = creator_login((string)($b['email'] ?? ''), (string)($b['password'] ?? ''));
      usleep(200000);
      if (!$r) err('Wrong email or password.', 401);
      creator_session($r);
      out(creator_dashboard($r));
    }
    if ($action==='logout' && $method==='POST') { session_on(); unset($_SESSION['cid'], $_SESSION['cfp']); out(['ok'=>true]); }
    if ($action==='forgot' && $method==='POST') {
      throttle('creatorforgot', 5, 3600000);
      creator_forgot((string)(body(2048)['email'] ?? ''));
      out(['ok'=>true]);   // the same answer whether or not the email has an account
    }
    if ($action==='reset' && $method==='POST') {
      throttle('creatorreset', 10, 3600000);
      $b = body(2048);
      $r = creator_reset((string)($b['token'] ?? ''), (string)($b['password'] ?? ''));
      if (isset($r['error'])) err($r['error']);
      creator_session($r['creator']);
      out(creator_dashboard($r['creator']));
    }
    $me = current_creator();
    if (!$me && $action==='me' && $method==='GET') out(['creator'=>null]);   // signed out: show the landing page
    if (!$me) err('Please sign in.', 401);
    if ($action==='me' && $method==='GET') out(creator_dashboard($me));
    if ($action==='me' && $method==='PATCH') {
      $r = creator_update_self($me['id'], body(8192));
      if (isset($r['error'])) err($r['error']);
      creator_session($r['creator']);   // keeps this browser signed in after a password change
      out(creator_dashboard($r['creator']));
    }
    if ($action==='ack' && $method==='POST') { creator_ack($me['id']); out(creator_dashboard(creator_row($me['id']))); }
    err('Not found', 404);
  }

  // ---- admin: discount codes ----
  if ($seg[0]==='codes') {
    require_admin('marketing');
    $cid = $seg[1] ?? '';
    if ($cid==='' && $method==='GET') out(codes_all());
    if ($cid==='' && $method==='POST') { $r=code_create(body()); isset($r['error'])?err($r['error']):out($r['code'],201); }
    if ($cid!=='' && $method==='PATCH') { $r=code_update($cid, body()); isset($r['error'])?err($r['error'], $r['error']==='Not found'?404:400):out($r['code']); }
    if ($cid!=='' && $method==='DELETE') { code_delete($cid)?out(['ok'=>true]):err('Not found',404); }
    err('Not found',404);
  }
  // ---- admin: creators ----
  if ($seg[0]==='creators') {
    require_admin('marketing');
    $cid = $seg[1] ?? '';
    if ($cid==='' && $method==='GET') out(creators_summary());
    if ($cid==='' && $method==='POST') { $r=creator_signup(body(16384), true); isset($r['error'])?err($r['error']):out(map_creator($r['creator']),201); }
    if ($cid==='program' && $method==='PATCH') out(program_set(body()));
    $sub = $seg[2] ?? '';
    if ($cid!=='' && $sub==='' && $method==='GET') { $c=creator_detail($cid); $c?out($c):err('Not found',404); }
    if ($cid!=='' && $sub==='' && $method==='PATCH') { $r=creator_admin_update($cid, body()); isset($r['error'])?err($r['error'], $r['error']==='Not found'?404:400):out($r['creator']); }
    if ($cid!=='' && $sub==='' && $method==='DELETE') { creator_delete($cid)?out(['ok'=>true]):err('Not found',404); }
    if ($sub==='payouts' && $method==='POST') { $r=creator_payout_add($cid, body()); isset($r['error'])?err($r['error']):out($r['creator'],201); }
    if ($sub==='payouts' && $method==='DELETE') { creator_payout_delete($cid, (string)($seg[3] ?? ''))?out(creator_detail($cid)):err('Not found',404); }
    if ($sub==='password' && $method==='POST') { $r=creator_set_password($cid, (string)(body()['password'] ?? '')); isset($r['error'])?err($r['error']):out($r); }
    err('Not found',404);
  }

  // ---- admin: analytics / users ----
  if ($path==='analytics'){ require_admin('dashboard'); out(analytics()); }
  if ($path==='insights'){ require_admin('dashboard'); $rg=(string)($_GET['range']??'today'); out(insights(in_array($rg,['today','7d','30d'],true)?$rg:'today')); }
  if ($path==='live'){ require_admin('dashboard'); out(live_now()); }
  if ($path==='blockers'){ require_admin('dashboard'); out(sales_blockers()); }
  if ($path==='users'){ require_admin('customers'); out(users_all()); }
  if ($path==='settings'){ require_admin('settings'); if($method==='GET') out(settings_get()); out(settings_set(body())); }
  if ($path==='export/orders'){ require_admin('orders'); header('Content-Type: text/csv'); header('Content-Disposition: attachment; filename="fudgio-orders.csv"'); echo orders_csv(); exit; }
  if ($seg[0]==='users' && ($seg[2]??'')==='orders'){ require_admin('customers'); out(orders_all($seg[1])); }

  // ---- admin sign-in ----
  // Body: {user: 'owner' or a staff id, password}. An older dashboard sends
  // {token: <owner password>}, which still signs in as the owner.
  if ($path==='login' && $method==='POST'){
    if(!ip_allowed()) err('Forbidden: this device is not allowed to access the admin.',403);
    throttle('adminlogin', 20, 900000);   // brute-force protection, per device
    $b = body();
    $who = isset($b['user']) ? (string)$b['user'] : 'owner';
    $pass = (string)($b['password'] ?? ($b['token'] ?? ''));
    // A staff name is visible in the sign-in list, so cap guesses per account too.
    if (rate_count('adminfail:'.$who, 3600000) >= 20) err('Too many wrong passwords for this account. Please try again in an hour.', 429);
    $a = $pass !== '' ? admin_check_password($who, $pass) : null;
    usleep(250000);                        // constant-ish delay slows guessing further
    if (!$a) { rate_hit('adminfail:'.$who, client_ip()); err('Wrong password.', 401); }
    out(['ok'=>true, 'token'=>admin_session_start($a), 'admin'=>$a, 'permissions'=>admin_perms()]);
  }

  // ---- admin accounts ----
  if ($seg[0]==='admin') {
    $what = $seg[1] ?? '';
    // Public: the names in the sign-in list. Nothing else about the accounts.
    if ($what==='accounts' && $method==='GET') {
      if(!ip_allowed()) err('Forbidden: this device is not allowed to access the admin.',403);
      out(admin_accounts());
    }
    if ($what==='me' && $method==='GET') { $a=require_admin(); out(['admin'=>$a, 'permissions'=>admin_perms(), 'warnings'=>$a['owner'] ? security_warnings() : []]); }
    if ($what==='logout' && $method==='POST') { $t=admin_token(); if (str_starts_with($t,'s.')) admin_session_end($t); out(['ok'=>true]); }

    // Owner only: add, change and remove staff.
    if ($what==='owner' && $method==='PATCH') { require_admin('owner'); $r=admin_owner_rename(body()['name']??''); isset($r['error'])?err($r['error']):out($r['user']); }
    if ($what==='users') {
      require_admin('owner');
      $uid = $seg[2] ?? '';
      if ($uid==='' && $method==='GET')  out(['owner'=>admin_owner(), 'users'=>admin_users_all(), 'permissions'=>admin_perms()]);
      if ($uid==='' && $method==='POST') { $r=admin_user_create(body()); isset($r['error'])?err($r['error']):out($r['user'],201); }
      if ($uid!=='' && $method==='PATCH') { $r=admin_user_update($uid, body()); isset($r['error'])?err($r['error'], $r['error']==='Not found'?404:400):out($r['user']); }
      if ($uid!=='' && $method==='DELETE') { admin_user_delete($uid)?out(['ok'=>true]):err('Not found',404); }
    }
    err('Not found',404);
  }

  err('Not found: '.$path, 404);
} catch (Throwable $e) {
  // Never leak stack/DB details to the public; log them instead.
  error_log('Fudgio API error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
  $r = ['error'=>'Server error'];
  if (env('APP_DEBUG') === 'true') $r['detail'] = $e->getMessage();
  out($r, 500);
}
