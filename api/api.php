<?php
declare(strict_types=1);
/*
 * Production Desk – server API.
 * Every request is a POST with a JSON body: {"action": "...", ...}.
 * Logged-in requests send the session token in the X-Auth-Token header.
 */
require __DIR__ . '/db.php';
require __DIR__ . '/push.php';
require __DIR__ . '/gcal_lib.php';
require __DIR__ . '/update_lib.php';
require __DIR__ . '/share_lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

const COLS = ['jobs', 'clients', 'crew', 'gear', 'settings'];
const MAX_DOC = 1500000;   // bytes per document (logo included)

function out(array $a, int $code = 200): void { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }
function fail(string $msg, int $code = 400): void { out(['error' => $msg], $code); }
function str_in(array $in, string $k, int $max, bool $required = true): string {
  $v = isset($in[$k]) && is_scalar($in[$k]) ? trim((string)$in[$k]) : '';
  if ($required && $v === '') fail("Missing $k");
  if (mb_strlen($v) > $max) fail("$k is too long");
  return $v;
}
function random_code(int $bytes = 16): string { $b = random_bytes($bytes); $h = ''; for ($i = 0; $i < $bytes; $i++) $h .= sprintf('%02x', ord($b[$i])); return $h; }
function client_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? '0'); }

/* ---------- rate limiting ---------- */
function too_many(string $key, int $max, int $windowMs): bool {
  $k = hash('sha256', $key);
  $st = db()->prepare('SELECT COUNT(*) FROM pd_attempts WHERE k = ? AND at > ?');
  $st->execute([$k, now_ms() - $windowMs]);
  return (int)$st->fetchColumn() >= $max;
}
function note_attempt(string $key): void {
  db()->prepare('INSERT INTO pd_attempts (k, at) VALUES (?, ?)')->execute([hash('sha256', $key), now_ms()]);
  if (random_int(1, 50) === 1) db()->prepare('DELETE FROM pd_attempts WHERE at < ?')->execute([now_ms() - 86400000]);
}

/* ---------- sessions ---------- */
function token_from_request(): string {
  $t = $_SERVER['HTTP_X_AUTH_TOKEN'] ?? '';
  if ($t === '' && isset($_SERVER['HTTP_AUTHORIZATION']) && stripos($_SERVER['HTTP_AUTHORIZATION'], 'Bearer ') === 0) $t = substr($_SERVER['HTTP_AUTHORIZATION'], 7);
  return preg_match('/^[a-f0-9]{64}$/', $t) ? $t : '';
}
function new_session(int $uid, int $sid): string {
  $tok = random_code(32);
  $days = (int)(cfg()['session_days'] ?? 60);
  db()->prepare('INSERT INTO pd_sessions (token_hash, user_id, studio_id, expires_at, created_at) VALUES (?,?,?,?,?)')
      ->execute([hash('sha256', $tok), $uid, $sid, now_ms() + $days * 86400000, now_ms()]);
  return $tok;
}
/** @return array{uid:int,sid:int,role:string,th:string} */
function auth(): array {
  $t = token_from_request();
  if ($t === '') fail('Please log in', 401);
  $th = hash('sha256', $t);
  $st = db()->prepare('SELECT s.user_id, s.studio_id, s.expires_at, m.role FROM pd_sessions s JOIN pd_members m ON m.studio_id = s.studio_id AND m.user_id = s.user_id JOIN pd_studios st ON st.id = s.studio_id WHERE s.token_hash = ? AND st.status = ?');
  $st->execute([$th, 'active']);
  $r = $st->fetch();
  if (!$r || (int)$r['expires_at'] < now_ms()) fail('Your session has ended. Please log in again.', 401);
  return ['uid' => (int)$r['user_id'], 'sid' => (int)$r['studio_id'], 'role' => (string)$r['role'], 'th' => $th];
}
function no_crew(array $A): void { if ($A['role'] === 'crew') fail('Crew accounts can only view their own jobs', 403); }
function need_admin(array $A): void { if (!in_array($A['role'], ['owner', 'admin'], true)) fail('Only the studio owner or an admin can do this', 403); }

function me_payload(int $uid, int $sid): array {
  $u = db()->prepare('SELECT id, email, name FROM pd_users WHERE id = ?'); $u->execute([$uid]); $user = $u->fetch();
  $s = db()->prepare('SELECT s.id, s.name, m.role FROM pd_studios s JOIN pd_members m ON m.studio_id = s.id WHERE m.user_id = ? AND s.status = ? ORDER BY s.name');
  $s->execute([$uid, 'active']); $studios = $s->fetchAll();
  $cur = null; foreach ($studios as $x) if ((int)$x['id'] === $sid) $cur = $x;
  $m = db()->prepare('SELECT u.id, u.name, u.email, m.role FROM pd_members m JOIN pd_users u ON u.id = m.user_id WHERE m.studio_id = ? ORDER BY FIELD(m.role, "owner", "admin", "member", "crew"), u.name');
  $m->execute([$sid]);
  if ($cur && $cur['role'] === 'crew') $m = new ArrayIterator([]);   // crew don't see the team list
  return [
    'user' => ['id' => (int)$user['id'], 'email' => $user['email'], 'name' => $user['name']],
    'studio' => $cur ? ['id' => (int)$cur['id'], 'name' => $cur['name']] : null,
    'role' => $cur ? $cur['role'] : null,
    'studios' => array_map(fn($x) => ['id' => (int)$x['id'], 'name' => $x['name'], 'role' => $x['role']], $studios),
    'server_admin' => upd_is_server_admin($uid),
    'members' => array_map(fn($x) => ['id' => (int)$x['id'], 'name' => $x['name'], 'email' => $x['email'], 'role' => $x['role']], $m instanceof PDOStatement ? $m->fetchAll() : []),
  ];
}
function signed_in(int $uid, int $sid): void { out(['token' => new_session($uid, $sid), 'me' => me_payload($uid, $sid)]); }
function check_email(string $e): string {
  $e = mb_strtolower($e);
  if (!filter_var($e, FILTER_VALIDATE_EMAIL)) fail('Enter a valid email address');
  return $e;
}
function check_password(string $p): void { if (strlen($p) < 8) fail('Password must be at least 8 characters'); if (strlen($p) > 200) fail('Password is too long'); }
function find_invite(string $code): ?array {
  if (!preg_match('/^[a-f0-9]{32}$/', $code)) return null;
  $st = db()->prepare('SELECT i.*, s.name AS studio_name FROM pd_invites i JOIN pd_studios s ON s.id = i.studio_id WHERE i.code_hash = ? AND i.used_at IS NULL AND i.expires_at > ? AND s.status = ?');
  $st->execute([hash('sha256', $code), now_ms(), 'active']);
  return $st->fetch() ?: null;
}

/* ---------- documents ---------- */
function check_doc_key(array $d): array {
  $col = isset($d['col']) && is_string($d['col']) ? $d['col'] : '';
  $id = isset($d['id']) && is_string($d['id']) ? $d['id'] : '';
  if (!in_array($col, COLS, true)) fail('Unknown collection');
  if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) fail('Bad id');
  if ($col === 'settings' && $id !== 'main') fail('Bad id');
  return [$col, $id];
}
function put_doc(array $A, string $col, string $id, $data): int {
  if (!is_array($data)) fail('Data must be an object');
  $json = json_encode($data, JSON_UNESCAPED_UNICODE);
  if ($json === false || strlen($json) > MAX_DOC) fail('This item is too large to save');
  $t = now_ms();
  db()->prepare('INSERT INTO pd_docs (studio_id, col, id, data, updated_at, deleted, updated_by) VALUES (?,?,?,?,?,0,?)
                 ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at), deleted = 0, updated_by = VALUES(updated_by)')
      ->execute([$A['sid'], $col, $id, $json, $t, $A['uid']]);
  return $t;
}

/* ---------- notifications on job changes (sent after the response, so saving stays fast) ---------- */
$PUSH_QUEUE = [];
register_shutdown_function(function () {
  global $PUSH_QUEUE;
  if (!$PUSH_QUEUE) return;
  if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
  elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
  foreach ($PUSH_QUEUE as $fn) { try { $fn(); } catch (Throwable $e) { error_log('[production-desk push] ' . $e->getMessage()); } }
});
/** Exposing: update shares with partner studios after jobs change, then notify (after the response). */
function sync_shares(int $sid, array $ids): void {
  global $PUSH_QUEUE, $SH_TOUCHED;
  $notes = [];
  foreach (array_unique($ids) as $id) { try { $notes = array_merge($notes, sh_sync_job($sid, (string)$id, doc_get($sid, 'jobs', (string)$id))); } catch (Throwable $e) { error_log('[production-desk share] ' . $e->getMessage()); } }
  if ($notes) $PUSH_QUEUE[] = function () use ($notes) { sh_send($notes); };
  foreach ((array)$SH_TOUCHED as [$to, $mid]) queue_gcal((int)$to, [(string)$mid]);
  $SH_TOUCHED = [];
}
function queue_gcal(int $sid, array $ids): void {
  global $PUSH_QUEUE;
  if (!$ids || !gc_cfg()) return;
  $PUSH_QUEUE[] = function () use ($sid, $ids) { gc_jobs_changed($sid, $ids); };
}
function doc_get(int $sid, string $col, string $id): ?array {
  $q = db()->prepare('SELECT data FROM pd_docs WHERE studio_id = ? AND col = ? AND id = ? AND deleted = 0'); $q->execute([$sid, $col, $id]);
  $d = $q->fetchColumn(); if ($d === false) return null;
  $j = json_decode((string)$d, true); return is_array($j) ? $j : null;
}
function queue_job_events(array $A, string $id, ?array $old, array $new): void {
  global $PUSH_QUEUE;
  $PUSH_QUEUE[] = function () use ($A, $id, $old, $new) {
    $sid = $A['sid']; $uid = $A['uid'];
    $q = db()->prepare('SELECT name FROM pd_users WHERE id = ?'); $q->execute([$uid]); $actor = (string)$q->fetchColumn();
    $settings = doc_get($sid, 'settings', 'main') ?? []; $tz = studio_tz($settings);
    $others = array_values(array_diff(studio_member_ids($sid), [$uid]));   // never includes crew
    $links = crew_links($sid);
    $crewOnJob = array_values(array_diff(array_unique(array_merge(job_crew_uids($new, $links), $old ? job_crew_uids($old, $links) : [])), [$uid]));
    $title = (string)($new['title'] ?? 'Job'); $url = './#job-' . $id; $line = job_line($new, $tz);
    if ($old === null) {
      notify_users($sid, $others, 'newjobs', ['title' => 'New job: ' . $title, 'body' => trim($line . ' · added by ' . $actor, ' ·'), 'url' => $url]);
    } else {
      $st = (string)($new['status'] ?? ''); $ost = (string)($old['status'] ?? '');
      if ($st === 'Lost' && $ost !== 'Lost') notify_users($sid, array_merge($others, $crewOnJob), 'changes', ['title' => 'Job cancelled: ' . $title, 'body' => 'Marked as lost by ' . $actor, 'url' => $url]);
      elseif ($st !== 'Lost') {
        $moved = false; foreach (['date', 'endDate', 'time', 'location'] as $k) if ((string)($old[$k] ?? '') !== (string)($new[$k] ?? '')) $moved = true;
        if ($moved) notify_users($sid, array_merge($others, $crewOnJob), 'changes', ['title' => 'Job updated: ' . $title, 'body' => 'Now: ' . $line, 'url' => $url]);
      }
      $po = job_totals($old)['paid']; $tn = job_totals($new);
      if ($tn['paid'] > $po + 0.0001) notify_users($sid, $others, 'payments', ['title' => 'Payment received: ' . fmt_money($tn['paid'] - $po, $settings), 'body' => $title . ' · ' . ($tn['due'] > 0.0005 ? fmt_money($tn['due'], $settings) . ' still due' : 'paid in full'), 'url' => $url]);
    }
    // crew members linked to a team login get "you're on this job"
    $cids = fn($j) => array_values(array_filter(array_map(fn($r) => is_array($r) ? (string)($r['cid'] ?? '') : '', (array)($j['crew'] ?? []))));
    $added = array_diff($cids($new), $old ? $cids($old) : []);
    $to = [];
    foreach ($added as $cid) { if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $cid)) continue; $c = doc_get($sid, 'crew', $cid); if ($c && !empty($c['uid']) && (int)$c['uid'] !== $uid) $to[] = (int)$c['uid']; }
    if ($to && ($new['status'] ?? '') !== 'Lost') notify_users($sid, $to, 'assigned', ['title' => "You're on: " . $title, 'body' => $line, 'url' => $url]);
  };
}

/* ---------- router ---------- */
try {
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Use POST', 405);
  $raw = file_get_contents('php://input') ?: '';
  if (strlen($raw) > 8 * 1024 * 1024) fail('Request too large', 413);
  $in = json_decode($raw, true);
  if (!is_array($in)) fail('Bad request');
  $action = is_string($in['action'] ?? null) ? $in['action'] : '';
  $ip = client_ip();

  switch ($action) {
    case 'config':
      out(['allow_signup' => (bool)(cfg()['allow_signup'] ?? true)]);

    case 'signup': {
      $refSid = !empty($in['ref']) ? sh_sid_by_code((string)$in['ref']) : 0;          // freelancer invite link
      if (!$refSid && !(cfg()['allow_signup'] ?? true)) fail('New sign-ups are closed. Ask a studio owner for an invite link.', 403);
      if (too_many('signup|' . $ip, 5, 3600000)) fail('Too many sign-ups from this network. Try again later.', 429);
      $studio = str_in($in, 'studio', 120); $name = str_in($in, 'name', 120);
      $email = check_email(str_in($in, 'email', 190)); $pass = (string)($in['password'] ?? ''); check_password($pass);
      $q = db()->prepare('SELECT id FROM pd_users WHERE email = ?'); $q->execute([$email]);
      if ($q->fetch()) fail('This email already has an account. Log in instead.', 409);
      note_attempt('signup|' . $ip);
      $pdo = db(); $pdo->beginTransaction();
      $pdo->prepare('INSERT INTO pd_studios (name, created_at) VALUES (?, ?)')->execute([$studio, now_ms()]); $sid = (int)$pdo->lastInsertId();
      $pdo->prepare('INSERT INTO pd_users (email, name, pass_hash, created_at) VALUES (?,?,?,?)')->execute([$email, $name, password_hash($pass, PASSWORD_DEFAULT), now_ms()]); $uid = (int)$pdo->lastInsertId();
      $pdo->prepare('INSERT INTO pd_members (studio_id, user_id, role, created_at) VALUES (?,?,?,?)')->execute([$sid, $uid, 'owner', now_ms()]);
      put_doc(['sid' => $sid, 'uid' => $uid], 'settings', 'main', ['company' => $studio]);
      $pdo->commit();
      if ($refSid) { try { sh_connect($refSid, $sid); } catch (Throwable $e) { error_log('[production-desk share] ' . $e->getMessage()); } }
      signed_in($uid, $sid);
    }

    case 'login': {
      $email = check_email(str_in($in, 'email', 190)); $pass = (string)($in['password'] ?? '');
      $key = 'login|' . $ip . '|' . $email;
      if (too_many($key, 8, 900000) || too_many('loginip|' . $ip, 30, 900000)) fail('Too many attempts. Wait 15 minutes and try again.', 429);
      $q = db()->prepare('SELECT id, pass_hash FROM pd_users WHERE email = ?'); $q->execute([$email]); $u = $q->fetch();
      if (!$u || !password_verify($pass, $u['pass_hash'])) { note_attempt($key); note_attempt('loginip|' . $ip); fail('Wrong email or password', 401); }
      $uid = (int)$u['id'];
      if (password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT)) db()->prepare('UPDATE pd_users SET pass_hash = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $uid]);
      $m = db()->prepare('SELECT m.studio_id FROM pd_members m JOIN pd_studios s ON s.id = m.studio_id WHERE m.user_id = ? AND s.status = ? ORDER BY m.created_at LIMIT 1');
      $m->execute([$uid, 'active']); $sid = $m->fetchColumn();
      if (!$sid) fail('This account is not part of any studio. Ask the owner for a new invite link.', 403);
      signed_in($uid, (int)$sid);
    }

    case 'invite_info': {
      $inv = find_invite(str_in($in, 'code', 64));
      if (!$inv) fail('This invite link has expired or was already used. Ask for a new one.', 404);
      out(['studio' => $inv['studio_name'], 'role' => $inv['role']]);
    }

    case 'join': {
      if (too_many('join|' . $ip, 20, 900000)) fail('Too many attempts. Wait 15 minutes and try again.', 429);
      $inv = find_invite(str_in($in, 'code', 64));
      if (!$inv) fail('This invite link has expired or was already used. Ask for a new one.', 404);
      $email = check_email(str_in($in, 'email', 190)); $pass = (string)($in['password'] ?? '');
      $q = db()->prepare('SELECT id, pass_hash FROM pd_users WHERE email = ?'); $q->execute([$email]); $u = $q->fetch();
      $pdo = db(); $pdo->beginTransaction();
      if ($u) {
        if (!password_verify($pass, $u['pass_hash'])) { $pdo->rollBack(); note_attempt('join|' . $ip); fail('This email already has an account – enter its password to join', 401); }
        $uid = (int)$u['id'];
      } else {
        $name = str_in($in, 'name', 120); check_password($pass);
        $pdo->prepare('INSERT INTO pd_users (email, name, pass_hash, created_at) VALUES (?,?,?,?)')->execute([$email, $name, password_hash($pass, PASSWORD_DEFAULT), now_ms()]);
        $uid = (int)$pdo->lastInsertId();
      }
      $sid = (int)$inv['studio_id'];
      $pdo->prepare('INSERT IGNORE INTO pd_members (studio_id, user_id, role, created_at) VALUES (?,?,?,?)')->execute([$sid, $uid, $inv['role'], now_ms()]);
      $pdo->prepare('UPDATE pd_invites SET used_by = ?, used_at = ? WHERE code_hash = ?')->execute([$uid, now_ms(), $inv['code_hash']]);
      $pdo->commit();
      signed_in($uid, $sid);
    }

    case 'logout': {
      $t = token_from_request();
      if ($t !== '') db()->prepare('DELETE FROM pd_sessions WHERE token_hash = ?')->execute([hash('sha256', $t)]);
      out(['ok' => true]);
    }

    case 'me': { $A = auth(); out(['me' => me_payload($A['uid'], $A['sid'])]); }

    case 'studio_new': {
      $A = auth();
      if (!(cfg()['allow_signup'] ?? true)) fail('Creating new studios is switched off on this server.', 403);
      if (too_many('studionew|' . $A['uid'], 5, 86400000)) fail('Too many new studios today. Try again tomorrow.', 429);
      $studio = str_in($in, 'name', 120); if ($studio === '') fail('Give the studio a name');
      note_attempt('studionew|' . $A['uid']);
      $pdo = db(); $pdo->beginTransaction();
      $pdo->prepare('INSERT INTO pd_studios (name, created_at) VALUES (?, ?)')->execute([$studio, now_ms()]); $sid = (int)$pdo->lastInsertId();
      $pdo->prepare('INSERT INTO pd_members (studio_id, user_id, role, created_at) VALUES (?,?,?,?)')->execute([$sid, $A['uid'], 'owner', now_ms()]);
      put_doc(['sid' => $sid, 'uid' => $A['uid']], 'settings', 'main', ['company' => $studio]);
      $pdo->commit();
      db()->prepare('UPDATE pd_sessions SET studio_id = ? WHERE token_hash = ?')->execute([$sid, $A['th']]);
      out(['me' => me_payload($A['uid'], $sid)]);
    }

    case 'update_status': {
      $A = auth(); $adm = upd_is_server_admin($A['uid']); $st = upd_status();
      if (!$adm) $st = ['version' => $st['version'], 'last_update' => $st['last_update'], 'message' => $st['message']];
      out($st + ['is_admin' => $adm]);
    }

    case 'update_settings': {
      $A = auth(); if (!upd_is_server_admin($A['uid'])) fail('Only the server admin can change this', 403);
      $repo = trim((string)($in['repo'] ?? '')); $tok = trim((string)($in['token'] ?? ''));
      if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) fail('Repository should look like  username/production-desk');
      if ($tok !== '' && !preg_match('/^(github_pat_|ghp_)[A-Za-z0-9_]{20,}$/', $tok)) fail('That does not look like a GitHub key. It starts with github_pat_');
      upd_kv_set('upd_repo', $repo); if ($tok !== '') upd_kv_set('upd_token', $tok);
      out(['result' => upd_run(true), 'status' => upd_status()]);
    }

    case 'update_now': {
      $A = auth(); if (!upd_is_server_admin($A['uid'])) fail('Only the server admin can do this', 403);
      out(['result' => upd_run(!empty($in['force'])), 'status' => upd_status()]);
    }

    case 'update_ping': {
      $A = auth();
      if (!in_array($A['role'], ['owner', 'admin'], true) || (int)upd_kv_get('upd_check') > now_ms() - 15 * 60000) out(['result' => ['status' => 'skipped']]);
      out(['result' => upd_run(false)]);
    }

    case 'exposing': { $A = auth(); no_crew($A); out(sh_overview($A['sid'])); }

    case 'partner_add': {
      $A = auth(); no_crew($A); ensure_shares();
      if (too_many('partner|' . $A['sid'], 20, 3600000)) fail('Too many tries. Wait a while and try again.', 429);
      note_attempt('partner|' . $A['sid']);
      $p = sh_sid_by_code((string)($in['code'] ?? ''));
      if (!$p) fail('No studio has that code. Check it and try again.');
      if ($p === $A['sid']) fail('That is your own studio code');
      db()->prepare('INSERT IGNORE INTO pd_partners (studio_id, partner_id, created_at) VALUES (?,?,?)')->execute([$A['sid'], $p, now_ms()]);
      out(['sid' => $p, 'name' => sh_studio_name($p)]);
    }

    case 'ref_info': {
      if (too_many('refinfo|' . $ip, 60, 3600000)) fail('Too many tries', 429);
      note_attempt('refinfo|' . $ip);
      $p = sh_sid_by_code((string)($in['code'] ?? '')); if (!$p) fail('This invite link is not valid', 404);
      out(['studio' => sh_studio_name($p)]);
    }

    case 'partner_connect': {
      $A = auth(); no_crew($A);
      $p = sh_sid_by_code((string)($in['code'] ?? '')); if (!$p) fail('This invite link is not valid', 404);
      if ($p === $A['sid']) fail('That is your own studio');
      sh_connect($p, $A['sid']);
      out(['name' => sh_studio_name($p)]);
    }

    case 'partner_remove': {
      $A = auth(); no_crew($A); ensure_shares();
      db()->prepare('DELETE FROM pd_partners WHERE studio_id = ? AND partner_id = ?')->execute([$A['sid'], (int)($in['sid'] ?? 0)]);
      out(['ok' => true]);
    }

    case 'share_respond': {
      $A = auth(); no_crew($A);
      global $PUSH_QUEUE, $SH_TOUCHED;
      $notes = sh_respond($A['sid'], (int)($in['id'] ?? 0), !empty($in['accept']));
      $PUSH_QUEUE[] = function () use ($notes) { sh_send($notes); };
      foreach ((array)$SH_TOUCHED as [$to, $mid]) queue_gcal((int)$to, [(string)$mid]);
      out(sh_overview($A['sid']));
    }

    case 'switch': {
      $A = auth(); $sid = (int)($in['studio_id'] ?? 0);
      $q = db()->prepare('SELECT 1 FROM pd_members m JOIN pd_studios s ON s.id = m.studio_id WHERE m.studio_id = ? AND m.user_id = ? AND s.status = ?');
      $q->execute([$sid, $A['uid'], 'active']);
      if (!$q->fetch()) fail('You are not a member of that studio', 403);
      db()->prepare('UPDATE pd_sessions SET studio_id = ? WHERE token_hash = ?')->execute([$sid, $A['th']]);
      out(['me' => me_payload($A['uid'], $sid)]);
    }

    case 'sync': {
      $A = auth();
      if ($A['role'] === 'crew') {   // crew get only their own jobs, without any money, rebuilt fresh each time
        $links = crew_links($A['sid']); $docs = [];
        $q = db()->prepare("SELECT id, data FROM pd_docs WHERE studio_id = ? AND col = 'jobs' AND deleted = 0"); $q->execute([$A['sid']]);
        foreach ($q->fetchAll() as $r) { $j = json_decode((string)$r['data'], true); if (is_array($j) && in_array($A['uid'], job_crew_uids($j, $links), true)) $docs[] = ['col' => 'jobs', 'id' => $r['id'], 'deleted' => false, 'data' => crew_view($j, $A['uid'], $links)]; }
        $s = doc_get($A['sid'], 'settings', 'main') ?? [];
        $docs[] = ['col' => 'settings', 'id' => 'main', 'deleted' => false, 'data' => ['company' => (string)($s['company'] ?? ''), 'tz' => (string)($s['tz'] ?? '')]];
        out(['now' => now_ms(), 'more' => false, 'full' => true, 'docs' => $docs]);
      } $since = max(0, (int)($in['since'] ?? 0)); $now = now_ms();
      $from = $since > 0 ? $since - 5000 : 0;   // overlap so writes landing in the same moment are never missed
      $st = db()->prepare('SELECT col, id, data, updated_at, deleted FROM pd_docs WHERE studio_id = ? AND updated_at > ? ORDER BY updated_at LIMIT 2001');
      $st->execute([$A['sid'], $from]);
      $rows = $st->fetchAll(); $more = count($rows) > 2000; if ($more) array_pop($rows);
      $docs = [];
      foreach ($rows as $r) $docs[] = ['col' => $r['col'], 'id' => $r['id'], 'deleted' => (int)$r['deleted'] === 1, 'data' => (int)$r['deleted'] === 1 ? null : json_decode((string)$r['data'], true)];
      out(['now' => $more ? (int)end($rows)['updated_at'] : $now, 'more' => $more, 'docs' => $docs]);
    }

    case 'put': {
      $A = auth(); no_crew($A); [$col, $id] = check_doc_key($in);
      $old = $col === 'jobs' ? doc_get($A['sid'], 'jobs', $id) : null;
      $t = put_doc($A, $col, $id, $in['data'] ?? null);
      if ($col === 'jobs' && is_array($in['data'] ?? null)) { queue_job_events($A, $id, $old, $in['data']); queue_gcal($A['sid'], [$id]); sync_shares($A['sid'], [$id]); }
      out(['updated_at' => $t]);
    }

    case 'push_key': { auth(); out(['key' => vapid_keys()['pub']]); }

    case 'push_sub': {
      $A = auth(); $sub = $in['sub'] ?? null;
      $ep = is_array($sub) ? (string)($sub['endpoint'] ?? '') : ''; $k = is_array($sub) && is_array($sub['keys'] ?? null) ? $sub['keys'] : [];
      if (!preg_match(getenv('PD_ALLOW_HTTP_PUSH') ? '#^https?://[^\s]{10,1900}$#' : '#^https://[^\s]{10,1900}$#', $ep) || strlen(b64u_dec((string)($k['p256dh'] ?? ''))) !== 65 || strlen(b64u_dec((string)($k['auth'] ?? ''))) < 16) fail('Bad subscription');
      $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 120);
      db()->prepare('REPLACE INTO pd_push_subs (endpoint_hash, studio_id, user_id, endpoint, p256dh, auth, ua, created_at, fails) VALUES (?,?,?,?,?,?,?,?,0)')
          ->execute([hash('sha256', $ep), $A['sid'], $A['uid'], $ep, (string)$k['p256dh'], (string)$k['auth'], $ua, now_ms()]);
      out(['ok' => true]);
    }

    case 'push_unsub': {
      $A = auth(); $ep = (string)($in['endpoint'] ?? '');
      db()->prepare('DELETE FROM pd_push_subs WHERE endpoint_hash = ? AND user_id = ?')->execute([hash('sha256', $ep), $A['uid']]);
      out(['ok' => true]);
    }

    case 'prefs_get': {
      $A = auth(); $q = db()->prepare('SELECT COUNT(*) FROM pd_push_subs WHERE studio_id = ? AND user_id = ?'); $q->execute([$A['sid'], $A['uid']]);
      $devs = (int)$q->fetchColumn(); $q = db()->prepare('SELECT v FROM pd_kv WHERE k = ?'); $q->execute(['cron_last']);
      out(['prefs' => user_prefs($A['sid'], $A['uid']), 'devices' => $devs, 'cron_last' => (int)$q->fetchColumn()]);
    }

    case 'prefs_set': {
      $A = auth(); $p = is_array($in['prefs'] ?? null) ? $in['prefs'] : []; $cur = user_prefs($A['sid'], $A['uid']);
      foreach (PUSH_TYPES as $t) if (array_key_exists($t, $p)) $cur[$t] = (bool)$p[$t];
      db()->prepare('REPLACE INTO pd_prefs (studio_id, user_id, prefs) VALUES (?,?,?)')->execute([$A['sid'], $A['uid'], json_encode($cur)]);
      out(['prefs' => $cur]);
    }

    case 'gcal_status': {
      $A = auth(); $c = gc_cfg(); $r = $c ? gc_row($A['sid'], $A['uid']) : null; $n = 0;
      if ($r) { $q = db()->prepare('SELECT COUNT(*) FROM pd_gcal_ev WHERE studio_id = ? AND user_id = ?'); $q->execute([$A['sid'], $A['uid']]); $n = (int)$q->fetchColumn(); }
      $admin = in_array($A['role'], ['owner', 'admin'], true);
      out(['available' => (bool)$c, 'redirect' => $admin ? gc_redirect() : '', 'connected' => (bool)$r, 'email' => $r['email'] ?? '',
           'last_sync' => (int)($r['last_sync'] ?? 0), 'error' => (string)($r['last_error'] ?? ''), 'events' => $n,
           'server_admin' => upd_is_server_admin($A['uid']), 'scope' => 'https://www.googleapis.com/auth/calendar.app.created']);
    }

    case 'gcal_keys': {
      $A = auth(); if (!upd_is_server_admin($A['uid'])) fail('Only the server admin can change this', 403);
      $id = trim((string)($in['client_id'] ?? '')); $sec = trim((string)($in['client_secret'] ?? ''));
      if ($id === '' && $sec === '' && !empty($in['clear'])) { db()->prepare("DELETE FROM pd_kv WHERE k IN ('gc_id','gc_secret')")->execute(); out(['ok' => true]); }
      if (!preg_match('/^[0-9]+-[a-z0-9]+\.apps\.googleusercontent\.com$/', $id)) fail('Client ID should end with .apps.googleusercontent.com');
      if (strlen($sec) < 20 || strlen($sec) > 100 || preg_match('/\s/', $sec)) fail('That Client secret does not look right. It usually starts with GOCSPX-');
      upd_kv_set('gc_id', $id); upd_kv_set('gc_secret', $sec);
      out(['ok' => true]);
    }

    case 'gcal_start': {
      $A = auth(); $c = gc_cfg(); if (!$c) fail('Automatic Google Calendar is not switched on for this app yet');
      $app = (string)($in['app'] ?? '');
      $host = (string)($_SERVER['HTTP_HOST'] ?? '');
      if (!preg_match('#^https?://([^/?\#]+)(/[^?\#]*)?$#', $app, $m) || strcasecmp($m[1], $host) !== 0) fail('Bad app address');
      foreach (db()->query("SELECT k, v FROM pd_kv WHERE k LIKE 'gs\\_%'")->fetchAll() as $o) { $v = json_decode((string)$o['v'], true); if (!is_array($v) || (int)($v['exp'] ?? 0) < now_ms()) db()->prepare('DELETE FROM pd_kv WHERE k = ?')->execute([$o['k']]); }
      $state = random_code(16);
      db()->prepare('INSERT INTO pd_kv (k, v) VALUES (?, ?)')->execute(['gs_' . $state, json_encode(['sid' => $A['sid'], 'uid' => $A['uid'], 'app' => $app, 'exp' => now_ms() + 15 * 60000])]);
      $q = db()->prepare('SELECT email FROM pd_users WHERE id = ?'); $q->execute([$A['uid']]);
      $url = gc_ep('auth') . '?' . http_build_query(['client_id' => $c['id'], 'redirect_uri' => gc_redirect(), 'response_type' => 'code', 'scope' => GC_SCOPE,
        'access_type' => 'offline', 'prompt' => 'consent', 'include_granted_scopes' => 'true', 'state' => $state, 'login_hint' => (string)$q->fetchColumn()]);
      out(['url' => $url]);
    }

    case 'gcal_sync': {
      $A = auth(); if (!gc_cfg() || !gc_row($A['sid'], $A['uid'])) fail('Connect Google Calendar first');
      $n = gc_full_sync($A['sid'], $A['uid']); $r = gc_row($A['sid'], $A['uid']);
      out(['done' => $n, 'error' => (string)($r['last_error'] ?? ''), 'last_sync' => (int)($r['last_sync'] ?? 0)]);
    }

    case 'gcal_disconnect': { $A = auth(); gc_disconnect($A['sid'], $A['uid']); out(['ok' => true]); }

    case 'cal_feed': {
      $A = auth(); ensure_feeds();
      if (!empty($in['reset'])) db()->prepare('DELETE FROM pd_feeds WHERE studio_id = ? AND user_id = ?')->execute([$A['sid'], $A['uid']]);
      $q = db()->prepare('SELECT token FROM pd_feeds WHERE studio_id = ? AND user_id = ?'); $q->execute([$A['sid'], $A['uid']]);
      $tok = (string)($q->fetchColumn() ?: '');
      if ($tok === '') {
        $tok = random_code(24);
        db()->prepare('INSERT INTO pd_feeds (token_hash, token, studio_id, user_id, created_at) VALUES (?,?,?,?,?)')->execute([hash('sha256', $tok), $tok, $A['sid'], $A['uid'], now_ms()]);
      }
      out(['token' => $tok]);
    }

    case 'push_test': {
      $A = auth(); $q = db()->prepare('SELECT name FROM pd_studios WHERE id = ?'); $q->execute([$A['sid']]); $studio = (string)$q->fetchColumn();
      $checks = ['curl' => function_exists('curl_init'), 'openssl' => function_exists('openssl_pkey_derive') && function_exists('openssl_sign'), 'hkdf' => function_exists('hash_hkdf')];
      $why = [400 => 'The push service rejected the message.', 401 => 'The push service refused the server’s signature.', 403 => 'The push service refused the server’s signature.',
              404 => 'This device registration has expired.', 410 => 'This device registration has expired.', 413 => 'Message too large.', 429 => 'Too many messages; try again in a minute.',
              0 => 'The server could not reach the push service. Your host may block outgoing connections (ask them to allow HTTPS to fcm.googleapis.com and web.push.apple.com).'];
      $q = db()->prepare('SELECT * FROM pd_push_subs WHERE studio_id = ? AND user_id = ?'); $q->execute([$A['sid'], $A['uid']]);
      $dev = []; $n = 0; $only = (string)($in['endpoint'] ?? '');
      foreach ($q->fetchAll() as $s) {
        if ($only !== '' && !hash_equals((string)$s['endpoint_hash'], hash('sha256', $only))) continue;
        $host = (string)parse_url((string)$s['endpoint'], PHP_URL_HOST); $code = -1; $err = '';
        try { $code = push_send($s, ['title' => 'Notifications are on', 'body' => 'Alerts from ' . $studio . ' will appear here.', 'url' => './#notifs', 'tag' => 'test']); }
        catch (Throwable $e) { $err = 'Server could not prepare the message: ' . $e->getMessage(); }
        $ok = $code >= 200 && $code < 300;
        if ($ok) { $n++; db()->prepare('UPDATE pd_push_subs SET last_ok = ?, fails = 0 WHERE endpoint_hash = ?')->execute([now_ms(), $s['endpoint_hash']]); }
        elseif ($code === 404 || $code === 410) db()->prepare('DELETE FROM pd_push_subs WHERE endpoint_hash = ?')->execute([$s['endpoint_hash']]);
        $msg = $ok ? '' : ($err ?: ($why[$code] ?? ('Push service answered ' . $code . '.')));
        if (!$ok && in_array($code, [401, 403], true)) $msg .= ' Put your real email in api/config.php as  \'push_subject\' => \'mailto:yourname@gmail.com\',  and make sure the server clock is correct, then tap Check again.';
        $reason = (string)($GLOBALS['PUSH_LAST'] ?? '');
        if (!$ok && $reason !== '' && $err === '') $msg .= ' (' . $reason . ')';
        $dev[] = ['host' => $host, 'code' => $code, 'ok' => $ok, 'error' => $msg, 'this' => $only !== ''];
      }
      $q = db()->prepare('SELECT v FROM pd_kv WHERE k = ?'); $q->execute(['cron_last']);
      out(['delivered' => $n, 'devices' => $dev, 'checks' => $checks, 'cron_last' => (int)$q->fetchColumn(), 'key' => vapid_keys()['pub']]);
    }

    case 'bulk': {
      $A = auth(); no_crew($A); $docs = $in['docs'] ?? null;
      if (!is_array($docs) || count($docs) > 500) fail('Send up to 500 items at a time');
      $pdo = db(); $pdo->beginTransaction(); $n = 0;
      $jobIds = [];
      foreach ($docs as $d) { if (!is_array($d)) continue; [$col, $id] = check_doc_key($d); put_doc($A, $col, $id, $d['data'] ?? null); $n++; if ($col === 'jobs') $jobIds[] = $id; }
      $pdo->commit(); queue_gcal($A['sid'], $jobIds); sync_shares($A['sid'], $jobIds); out(['saved' => $n]);
    }

    case 'del': {
      $A = auth(); no_crew($A); [$col, $id] = check_doc_key($in);
      db()->prepare('UPDATE pd_docs SET data = NULL, deleted = 1, updated_at = ?, updated_by = ? WHERE studio_id = ? AND col = ? AND id = ?')
          ->execute([now_ms(), $A['uid'], $A['sid'], $col, $id]);
      if ($col === 'jobs') { queue_gcal($A['sid'], [$id]); sync_shares($A['sid'], [$id]); }
      out(['ok' => true]);
    }

    case 'invite': {
      $A = auth(); need_admin($A);
      $role = in_array($in['role'] ?? '', ['admin', 'member'], true) ? $in['role'] : 'member';   // freelancers join as their own studio instead of crew logins
      if ($role === 'admin' && $A['role'] !== 'owner') fail('Only the owner can invite admins', 403);
      $code = random_code();
      db()->prepare('INSERT INTO pd_invites (code_hash, studio_id, role, created_by, created_at, expires_at) VALUES (?,?,?,?,?,?)')
          ->execute([hash('sha256', $code), $A['sid'], $role, $A['uid'], now_ms(), now_ms() + 7 * 86400000]);
      out(['code' => $code, 'role' => $role, 'days' => 7]);
    }

    case 'member_remove': {
      $A = auth(); need_admin($A); $uid = (int)($in['user_id'] ?? 0);
      if ($uid === $A['uid']) fail('You cannot remove yourself');
      $q = db()->prepare('SELECT role FROM pd_members WHERE studio_id = ? AND user_id = ?'); $q->execute([$A['sid'], $uid]); $role = $q->fetchColumn();
      if (!$role) fail('Not a member', 404);
      if ($role === 'owner') fail('The owner cannot be removed', 403);
      if ($role === 'admin' && $A['role'] !== 'owner') fail('Only the owner can remove an admin', 403);
      db()->prepare('DELETE FROM pd_members WHERE studio_id = ? AND user_id = ?')->execute([$A['sid'], $uid]);
      db()->prepare('DELETE FROM pd_sessions WHERE studio_id = ? AND user_id = ?')->execute([$A['sid'], $uid]);
      gc_forget($A['sid'], $uid);
      out(['me' => me_payload($A['uid'], $A['sid'])]);
    }

    case 'member_role': {
      $A = auth(); if ($A['role'] !== 'owner') fail('Only the owner can change roles', 403);
      $uid = (int)($in['user_id'] ?? 0); $role = in_array($in['role'] ?? '', ['admin', 'member', 'crew'], true) ? $in['role'] : 'member';
      if ($uid === $A['uid']) fail('You are the owner');
      db()->prepare("UPDATE pd_members SET role = ? WHERE studio_id = ? AND user_id = ? AND role <> 'owner'")->execute([$role, $A['sid'], $uid]);
      out(['me' => me_payload($A['uid'], $A['sid'])]);
    }

    case 'account': {
      $A = auth();
      if (isset($in['name'])) { $n = str_in($in, 'name', 120); db()->prepare('UPDATE pd_users SET name = ? WHERE id = ?')->execute([$n, $A['uid']]); }
      if (isset($in['new_password'])) {
        $q = db()->prepare('SELECT pass_hash FROM pd_users WHERE id = ?'); $q->execute([$A['uid']]);
        if (!password_verify((string)($in['old_password'] ?? ''), (string)$q->fetchColumn())) fail('Current password is wrong', 401);
        $np = (string)$in['new_password']; check_password($np);
        db()->prepare('UPDATE pd_users SET pass_hash = ? WHERE id = ?')->execute([password_hash($np, PASSWORD_DEFAULT), $A['uid']]);
        db()->prepare('DELETE FROM pd_sessions WHERE user_id = ? AND token_hash <> ?')->execute([$A['uid'], $A['th']]);
      }
      out(['me' => me_payload($A['uid'], $A['sid'])]);
    }

    case 'studio_rename': {
      $A = auth(); need_admin($A); $n = str_in($in, 'name', 120);
      db()->prepare('UPDATE pd_studios SET name = ? WHERE id = ?')->execute([$n, $A['sid']]);
      out(['me' => me_payload($A['uid'], $A['sid'])]);
    }

    default: fail('Unknown action');
  }
} catch (Throwable $e) {
  if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
  error_log('[production-desk] ' . $e->getMessage());
  $msg = $e instanceof PDOException && stripos($e->getMessage(), 'connect') !== false ? 'Cannot connect to the database. Check api/config.php.' : 'Server error. Please try again.';
  out(['error' => $msg], 500);
}
