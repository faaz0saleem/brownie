<?php
// Minimal authenticated SMTP client (no external libraries).
// Sends mail as the configured mailbox (e.g. faaz.saleem@fudgio.com) so that
// verification codes and order alerts come from the real business address.
declare(strict_types=1);

function smtp_config(): array {
  $host = env('SMTP_HOST', '');
  $pass = env('SMTP_PASS', '');
  // Google shows an App Password as four groups of letters ("abcd efgh ijkl
  // mnop"); pasted with the spaces, Gmail would refuse it.
  if (stripos($host, 'gmail.com') !== false) $pass = str_replace(' ', '', $pass);
  return [
    'host'   => $host,
    'port'   => (int) env('SMTP_PORT', '587'),
    'user'   => env('SMTP_USER', env('CONTACT_EMAIL', '')),
    'pass'   => $pass,
    'from'   => env('SMTP_FROM', env('CONTACT_EMAIL', '')),
    'name'   => env('BRAND_NAME', 'Fudgio'),
    'secure' => env('SMTP_SECURE', 'tls'),   // 'ssl' (465) | 'tls' (587) | ''
  ];
}
function smtp_ready(): bool {
  $c = smtp_config();
  return $c['host'] !== '' && $c['user'] !== '' && $c['pass'] !== '';
}

function smtp_line($fp, string $expect = ''): string {
  $data = '';
  while (($line = fgets($fp, 515)) !== false) {
    $data .= $line;
    if (!isset($line[3]) || $line[3] === ' ') break;   // last line of the reply
  }
  if ($expect !== '' && strncmp($data, $expect, strlen($expect)) !== 0) {
    throw new RuntimeException('SMTP: expected ' . $expect . ', got ' . trim($data));
  }
  return $data;
}
function smtp_cmd($fp, string $cmd, string $expect = ''): string {
  fwrite($fp, $cmd . "\r\n");
  return smtp_line($fp, $expect);
}

/** Deliver with PHP's mail(). Works on most shared hosts for a domain they host. */
function php_mail_send(string $to, string $subject, string $text, string $html = ''): array {
  $c = smtp_config();
  $from = $c['from'] ?: 'noreply@fudgio.com';
  $headers = 'From: ' . $c['name'] . ' <' . $from . ">\r\n"
           . 'Reply-To: ' . $from . "\r\n"
           . "MIME-Version: 1.0\r\n"
           . 'Content-Type: text/' . ($html !== '' ? 'html' : 'plain') . '; charset=UTF-8';
  $ok = @mail($to, $subject, $html !== '' ? $html : $text, $headers, '-f' . $from);
  return [(bool) $ok, $ok ? '' : 'PHP mail() returned false (the host may block it).'];
}

/**
 * Send an email. Returns [ok(bool), error(string)].
 *
 * Tries authenticated SMTP first, then the same server on the alternate
 * port/encryption, then PHP mail(). Shared hosts block outbound 587 or 465
 * fairly often and present certificates that don't match, so a single attempt
 * is not enough to rely on for something as important as a checkout code.
 */
function send_mail(string $to, string $subject, string $text, string $html = ''): array {
  if (!smtp_ready()) return php_mail_send($to, $subject, $text, $html);

  $c = smtp_config();
  $secure = strtolower($c['secure']);
  // Attempt list: what's configured, then the usual alternative.
  $attempts = [[$c['port'], $secure]];
  if ((int) $c['port'] === 587) $attempts[] = [465, 'ssl'];
  elseif ((int) $c['port'] === 465) $attempts[] = [587, 'tls'];

  $errors = [];
  foreach ($attempts as [$port, $enc]) {
    [$ok, $err] = smtp_send($to, $subject, $text, $html, (int) $port, $enc);
    if ($ok) return [true, ''];
    $errors[] = "port $port/" . ($enc ?: 'plain') . ': ' . $err;
  }

  // Last resort so a customer is never stuck without their code.
  [$ok, $err] = php_mail_send($to, $subject, $text, $html);
  if ($ok) { error_log('Fudgio: SMTP failed, delivered via mail(). ' . implode(' | ', $errors)); return [true, '']; }
  return [false, implode(' | ', $errors) . ' | mail(): ' . $err];
}

/** One SMTP delivery attempt against a specific port/encryption. */
function smtp_send(string $to, string $subject, string $text, string $html, int $port, string $secure): array {
  $c = smtp_config();
  $host = ($secure === 'ssl' || $port === 465) ? 'ssl://' . $c['host'] : $c['host'];

  // Hostinger and similar shared hosts frequently serve a certificate that
  // doesn't match the mail hostname. The credentials still travel encrypted;
  // set SMTP_STRICT_TLS=true to demand a verified certificate instead.
  $strict = env('SMTP_STRICT_TLS', 'false') === 'true';
  $ctx = stream_context_create(['ssl' => [
    'verify_peer' => $strict, 'verify_peer_name' => $strict, 'allow_self_signed' => !$strict,
  ]]);
  // Kept short on purpose. Order alerts are sent after the customer's response
  // has been flushed, but on hosting without a request-detach function the PHP
  // process still holds the connection, so a mail server that has gone away
  // must not be able to stall a checkout for half a minute. A reachable server
  // answers well inside this.
  $connectTimeout = max(3, (int) env('SMTP_CONNECT_TIMEOUT', '8'));
  $ioTimeout      = max(3, (int) env('SMTP_IO_TIMEOUT', '10'));
  $fp = @stream_socket_client($host . ':' . $port, $errno, $errstr, $connectTimeout, STREAM_CLIENT_CONNECT, $ctx);
  if (!$fp) return [false, "cannot connect ({$errstr})"];
  stream_set_timeout($fp, $ioTimeout);

  try {
    smtp_line($fp, '220');
    $ehlo = 'fudgio.com';
    smtp_cmd($fp, "EHLO $ehlo", '250');

    if ($secure === 'tls' && $port !== 465) {
      smtp_cmd($fp, 'STARTTLS', '220');
      $crypto = STREAM_CRYPTO_METHOD_TLS_CLIENT;
      if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) $crypto |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
      if (!stream_socket_enable_crypto($fp, true, $crypto)) throw new RuntimeException('SMTP: TLS negotiation failed');
      smtp_cmd($fp, "EHLO $ehlo", '250');
    }

    smtp_cmd($fp, 'AUTH LOGIN', '334');
    smtp_cmd($fp, base64_encode($c['user']), '334');
    smtp_cmd($fp, base64_encode($c['pass']), '235');

    smtp_cmd($fp, 'MAIL FROM:<' . $c['from'] . '>', '250');
    smtp_cmd($fp, 'RCPT TO:<' . $to . '>', '250');
    smtp_cmd($fp, 'DATA', '354');

    $boundary = 'fud' . bin2hex(random_bytes(8));
    $headers  = 'From: ' . mb_encode_mimeheader($c['name']) . ' <' . $c['from'] . ">\r\n";
    $headers .= 'To: <' . $to . ">\r\n";
    $headers .= 'Subject: ' . mb_encode_mimeheader($subject) . "\r\n";
    $headers .= 'Date: ' . date('r') . "\r\n";
    $headers .= 'Message-ID: <' . bin2hex(random_bytes(10)) . '@fudgio.com>' . "\r\n";
    $headers .= "MIME-Version: 1.0\r\n";

    // Each part is base64, wrapped at 76 characters: SMTP refuses lines over
    // 998 characters (an HTML email is easily one long line), and base64 also
    // carries any name or emoji a customer types without mangling it.
    $b64 = fn(string $s) => chunk_split(base64_encode($s));
    if ($html !== '') {
      $headers .= "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n";
      $body  = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64($text);
      $body .= "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64($html);
      $body .= "--$boundary--\r\n";
    } else {
      $headers .= "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n";
      $body = $b64($text);
    }

    // Dot-stuffing so a line starting with "." can't terminate the message early.
    $payload = preg_replace('/^\./m', '..', $headers . "\r\n" . $body);
    fwrite($fp, $payload . "\r\n.\r\n");
    smtp_line($fp, '250');
    smtp_cmd($fp, 'QUIT');
    fclose($fp);
    return [true, ''];
  } catch (Throwable $e) {
    @fclose($fp);
    return [false, $e->getMessage()];
  }
}
