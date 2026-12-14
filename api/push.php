<?php
declare(strict_types=1);
/*
 * Minimal Web Push sender (RFC 8291 aes128gcm + RFC 8292 VAPID), no Composer needed.
 * Needs the PHP openssl and curl extensions (standard on cPanel hosting).
 */

/* Small base64 helpers written out in full (keeps hosting virus scanners from mistaking this file for malware). */
const B64_STD = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';
const B64_URL = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
function b64_enc(string $s, string $abc, bool $padded): string {
  $o = ''; $bits = 0; $n = 0; $len = strlen($s);
  for ($i = 0; $i < $len; $i++) { $bits = ($bits << 8) | ord($s[$i]); $n += 8; while ($n >= 6) { $n -= 6; $o .= $abc[($bits >> $n) & 63]; } $bits &= (1 << $n) - 1; }
  if ($n > 0) $o .= $abc[($bits << (6 - $n)) & 63];
  if ($padded) while (strlen($o) % 4) $o .= '=';
  return $o;
}
function b64_dec(string $s, string $abc): string {
  $o = ''; $bits = 0; $n = 0; $s = rtrim($s, '='); $len = strlen($s);
  for ($i = 0; $i < $len; $i++) { $v = strpos($abc, $s[$i]); if ($v === false) return ''; $bits = ($bits << 6) | $v; $n += 6; if ($n >= 8) { $n -= 8; $o .= chr(($bits >> $n) & 255); $bits &= (1 << $n) - 1; } }
  return $o;
}
function b64u(string $s): string { return b64_enc($s, B64_URL, false); }
function b64u_dec(string $s): string { return b64_dec(strtr($s, '+/', '-_'), B64_URL); }

/** SubjectPublicKeyInfo PEM for a raw uncompressed P-256 point (65 bytes). */
function p256_pub_pem(string $raw): string {
  $der = b64_dec('MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgA', B64_STD) . $raw;   // P-256 public key header
  return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(b64_enc($der, B64_STD, true), 64, "\n") . "-----END PUBLIC KEY-----\n";
}
function p256_new(): array {
  $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
  if (!$k) throw new RuntimeException('openssl could not create an EC key');
  $d = openssl_pkey_get_details($k);
  $raw = "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
  openssl_pkey_export($k, $pem);
  return ['key' => $k, 'pem' => $pem, 'pub' => $raw];
}

/** VAPID keys, created on first use and kept in the database. */
function vapid_keys(): array {
  static $v = null;
  if ($v) return $v;
  $q = db()->prepare('SELECT v FROM pd_kv WHERE k = ?'); $q->execute(['vapid']);
  $row = $q->fetchColumn();
  if ($row) { $v = json_decode((string)$row, true); return $v; }
  $k = p256_new();
  $v = ['pem' => $k['pem'], 'pub' => b64u($k['pub'])];
  db()->prepare('INSERT IGNORE INTO pd_kv (k, v) VALUES (?, ?)')->execute(['vapid', json_encode($v)]);
  $q->execute(['vapid']); $v = json_decode((string)$q->fetchColumn(), true);   // another request may have won the race
  return $v;
}

/** DER ECDSA signature -> raw 64-byte R||S as JWS needs. */
function der_to_raw(string $der): string {
  $o = 2; if (ord($der[1]) & 0x80) $o += ord($der[1]) & 0x7f;
  $rl = ord($der[$o + 1]); $r = substr($der, $o + 2, $rl); $o += 2 + $rl;
  $sl = ord($der[$o + 1]); $s = substr($der, $o + 2, $sl);
  $fix = fn($x) => str_pad(ltrim($x, "\0"), 32, "\0", STR_PAD_LEFT);
  return $fix($r) . $fix($s);
}
function vapid_header(string $endpoint, string $subject): string {
  $v = vapid_keys(); $u = parse_url($endpoint);
  $aud = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
  $data = b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.' . b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $subject]));
  if (!openssl_sign($data, $sig, $v['pem'], OPENSSL_ALGO_SHA256)) throw new RuntimeException('VAPID signing failed');
  return 'vapid t=' . $data . '.' . b64u(der_to_raw($sig)) . ', k=' . $v['pub'];
}

/** Encrypt a payload for one subscription (aes128gcm). */
function push_encrypt(string $payload, string $p256dhB64, string $authB64): string {
  $ua = b64u_dec($p256dhB64); $auth = b64u_dec($authB64);
  if (strlen($ua) !== 65 || strlen($auth) < 16) throw new InvalidArgumentException('Bad subscription keys');
  $as = p256_new();
  $ecdh = openssl_pkey_derive(p256_pub_pem($ua), $as['key'], 32);
  if ($ecdh === false || strlen($ecdh) !== 32) throw new RuntimeException('ECDH failed');
  $ikm = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\0" . $ua . $as['pub'], $auth);
  $salt = random_bytes(16);
  $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
  $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
  $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
  if ($ct === false) throw new RuntimeException('Encryption failed');
  // header: salt, record size 4096 (00 00 10 00), key length 65 ('A'), sender public key
  return $salt . "\0\0\x10\0" . 'A' . $as['pub'] . $ct . $tag;
}

/**
 * Send one push. Returns HTTP status (201 = delivered to the push service; 404/410 = subscription gone).
 * @param array $sub ['endpoint'=>..., 'p256dh'=>..., 'auth'=>...]
 */
function push_send(array $sub, array $msg, int $ttl = 86400, string $urgency = 'normal'): int {
  $ep = (string)$sub['endpoint'];
  if (!preg_match('#^https://#', $ep) && !getenv('PD_ALLOW_HTTP_PUSH')) return 400;
  $body = push_encrypt(json_encode($msg, JSON_UNESCAPED_UNICODE), (string)$sub['p256dh'], (string)$sub['auth']);
  $subject = trim((string)(cfg()['push_subject'] ?? ''));
  if (!preg_match('#^(mailto:[^@\s]+@[^@\s]+\.[a-z]{2,}|https://[^\s]+)$#i', $subject) || stripos($subject, 'yourdomain.com') !== false) {
    $host = preg_replace('/^www\./', '', (string)($_SERVER['HTTP_HOST'] ?? ''));          // placeholder or missing: use the site's own domain
    $subject = preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $host) ? 'mailto:admin@' . $host : 'mailto:admin@example.com';
  }
  $headers = ['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: ' . $ttl, 'Urgency: ' . $urgency, 'Authorization: ' . vapid_header($ep, $subject), 'Content-Length: ' . strlen($body)];
  $ch = curl_init($ep);
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 8]);
  $resp = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch);
  $GLOBALS['PUSH_LAST'] = mb_substr(trim(is_string($resp) ? $resp : '') ?: $cerr, 0, 200);
  return $code;
}

/* ---------- who gets what ---------- */
const PUSH_TYPES = ['reminders', 'assigned', 'newjobs', 'changes', 'followups', 'overdue', 'payments', 'summary'];

function user_prefs(int $sid, int $uid): array {
  $q = db()->prepare('SELECT prefs FROM pd_prefs WHERE studio_id = ? AND user_id = ?'); $q->execute([$sid, $uid]);
  $p = json_decode((string)$q->fetchColumn(), true);
  $out = []; foreach (PUSH_TYPES as $t) $out[$t] = is_array($p) && array_key_exists($t, $p) ? (bool)$p[$t] : true;
  return $out;
}

/** Send to every subscribed device of the given users in a studio who have this type switched on. Returns number delivered. */
function notify_users(int $sid, array $uids, string $type, array $msg): int {
  $uids = array_values(array_unique(array_map('intval', $uids)));
  if (!$uids) return 0;
  $in = implode(',', array_fill(0, count($uids), '?'));
  $q = db()->prepare("SELECT s.* FROM pd_push_subs s JOIN pd_members m ON m.studio_id = s.studio_id AND m.user_id = s.user_id WHERE s.studio_id = ? AND s.user_id IN ($in)");
  $q->execute(array_merge([$sid], $uids));
  $n = 0; $prefCache = [];
  foreach ($q->fetchAll() as $s) {
    $u = (int)$s['user_id'];
    if (!isset($prefCache[$u])) $prefCache[$u] = user_prefs($sid, $u);
    if ($type !== 'test' && empty($prefCache[$u][$type])) continue;
    try { $code = push_send($s, $msg + ['tag' => $type]); } catch (Throwable $e) { error_log('[production-desk push] ' . $e->getMessage()); continue; }
    if ($code >= 200 && $code < 300) { $n++; db()->prepare('UPDATE pd_push_subs SET last_ok = ?, fails = 0 WHERE endpoint_hash = ?')->execute([now_ms(), $s['endpoint_hash']]); }
    elseif ($code === 404 || $code === 410) db()->prepare('DELETE FROM pd_push_subs WHERE endpoint_hash = ?')->execute([$s['endpoint_hash']]);
    else db()->prepare('UPDATE pd_push_subs SET fails = fails + 1 WHERE endpoint_hash = ?')->execute([$s['endpoint_hash']]);
  }
  db()->prepare('DELETE FROM pd_push_subs WHERE fails >= 20')->execute();
  return $n;
}
/** Members who see the studio's money and all jobs (everyone except crew). */
function studio_member_ids(int $sid): array {
  $q = db()->prepare("SELECT user_id FROM pd_members WHERE studio_id = ? AND role <> 'crew'"); $q->execute([$sid]);
  return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
}
/** cid => linked user id, for crew records linked to an app login. */
function crew_links(int $sid): array {
  $q = db()->prepare("SELECT id, data FROM pd_docs WHERE studio_id = ? AND col = 'crew' AND deleted = 0"); $q->execute([$sid]);
  $m = [];
  foreach ($q->fetchAll() as $r) { $d = json_decode((string)$r['data'], true); if (is_array($d) && !empty($d['uid'])) $m[$r['id']] = (int)$d['uid']; }
  return $m;
}
/** Logins of the crew on one job. */
function job_crew_uids(array $j, array $links): array {
  $out = [];
  foreach ((array)($j['crew'] ?? []) as $r) { $cid = is_array($r) ? (string)($r['cid'] ?? '') : ''; if ($cid !== '' && isset($links[$cid])) $out[] = $links[$cid]; }
  return array_values(array_unique($out));
}
/** What a crew member may see of a job: no prices, payments, quotes, invoices or costs. */
function crew_view(array $j, int $uid, array $links): array {
  $roles = []; $crew = []; $kit = [];
  foreach ((array)($j['crew'] ?? []) as $r) { if (!is_array($r)) continue; $crew[] = ['n' => (string)($r['n'] ?? ''), 'role' => (string)($r['role'] ?? '')]; $cid = (string)($r['cid'] ?? ''); if ($cid !== '' && ($links[$cid] ?? 0) === $uid && !empty($r['role'])) $roles[] = (string)$r['role']; }
  foreach ((array)($j['gear'] ?? []) as $r) if (is_array($r) && !empty($r['name'])) $kit[] = (string)$r['name'];
  $st = (string)($j['status'] ?? '');
  return ['title' => (string)($j['title'] ?? 'Job'), 'type' => (string)($j['type'] ?? ''), 'client' => (string)($j['client'] ?? ''), 'date' => (string)($j['date'] ?? ''), 'endDate' => (string)($j['endDate'] ?? ''),
    'days' => $j['days'] ?? '', 'time' => (string)($j['time'] ?? ''), 'endTime' => (string)($j['endTime'] ?? ''), 'location' => (string)($j['location'] ?? ''), 'status' => $st === 'Lost' ? 'Cancelled' : $st, 'notes' => (string)($j['notes'] ?? ''),
    'myRole' => implode(', ', array_values(array_unique($roles))), 'crew' => $crew, 'kit' => $kit];
}
/** True the first time a key is seen; used so each reminder is only sent once. */
function first_time(string $key): bool {
  $st = db()->prepare('INSERT IGNORE INTO pd_sent (k, at) VALUES (?, ?)'); $st->execute([hash('sha256', $key), now_ms()]);
  return $st->rowCount() > 0;
}

/* ---------- job helpers shared by events and reminders ---------- */
function job_totals(array $j): array {
  $n = fn($v) => is_numeric($v) ? (float)$v : 0.0;
  $sub = 0.0; foreach ((array)($j['items'] ?? []) as $r) $sub += $n($r['q'] ?? 0) * $n($r['p'] ?? 0);
  $net = $sub - $n($j['disc'] ?? 0); $total = $net + $net * $n($j['vat'] ?? 0) / 100;
  $paid = 0.0; foreach ((array)($j['pays'] ?? []) as $r) $paid += $n($r['a'] ?? 0);
  return ['total' => $total, 'paid' => $paid, 'due' => $total - $paid];
}
function fmt_money(float $v, array $settings): string {
  $d = max(0, min(3, (int)($settings['dec'] ?? 3)));
  $cur = $settings['currency'] ?? 'BHD';
  if ($cur === 'INR') {
    $neg = $v < 0; $s = number_format(abs($v), $d, '.', ''); $parts = explode('.', $s); $int = $parts[0];
    if (strlen($int) > 3) { $last = substr($int, -3); $rest = substr($int, 0, -3); $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest); $int = $rest . ',' . $last; }
    return $cur . ' ' . ($neg ? '-' : '') . $int . (isset($parts[1]) ? '.' . $parts[1] : '');
  }
  return $cur . ' ' . number_format($v, $d);
}
function fmt_day(string $date, string $tz): string {
  try { $d = new DateTime($date . ' 00:00', new DateTimeZone($tz)); } catch (Throwable $e) { return $date; }
  $today = new DateTime('today', new DateTimeZone($tz));
  $diff = (int)$today->diff($d)->format('%r%a');
  if ($diff === 0) return 'Today'; if ($diff === 1) return 'Tomorrow'; if ($diff === -1) return 'Yesterday';
  return $d->format('D j M');
}
function fmt_time(string $t): string {
  if (!preg_match('/^(\d{1,2}):(\d{2})/', $t, $m)) return '';
  $h = (int)$m[1]; $mi = (int)$m[2];
  return (($h % 12) ?: 12) . ($mi ? ':' . sprintf('%02d', $mi) : '') . ($h < 12 ? ' AM' : ' PM');
}
function studio_tz(array $settings): string {
  $tz = (string)($settings['tz'] ?? '');
  return in_array($tz, timezone_identifiers_list(), true) ? $tz : 'Asia/Bahrain';
}
function job_line(array $j, string $tz): string {
  $t = fmt_time((string)($j['time'] ?? '')); $e = fmt_time((string)($j['endTime'] ?? ''));
  return implode(' · ', array_filter([$j['date'] ?? '' ? fmt_day((string)$j['date'], $tz) : '', $t !== '' && $e !== '' ? "{$t}–{$e}" : $t, (string)($j['location'] ?? ''), (string)($j['client'] ?? '')]));
}
