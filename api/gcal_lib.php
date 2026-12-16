<?php
declare(strict_types=1);
/*
 * Production Desk – automatic Google Calendar sync.
 * Each person connects their own Google account once. The app then keeps a "Production Desk" calendar
 * in that account up to date: jobs are added, changed and removed the moment they are saved.
 * Owners/team see every booking; crew only their own jobs. Prices, payments and invoices are never sent.
 * Needs google_client_id + google_client_secret in config.php (see README → AUTOMATIC GOOGLE CALENDAR).
 */

const GC_SCOPE = 'openid email https://www.googleapis.com/auth/calendar.app.created';

function gc_ep(string $k): string {
  $mock = getenv('PD_GOOGLE_MOCK');           // test servers only
  if ($mock) return rtrim($mock, '/') . '/' . $k;
  return [
    'auth' => 'https://accounts.google.com/o/oauth2/v2/auth',
    'token' => 'https://oauth2.googleapis.com/token',
    'revoke' => 'https://oauth2.googleapis.com/revoke',
    'api' => 'https://www.googleapis.com/calendar/v3',
  ][$k];
}
function gc_cfg(): ?array {
  $c = cfg(); $id = trim((string)($c['google_client_id'] ?? '')); $sec = trim((string)($c['google_client_secret'] ?? ''));
  if ($id === '' || $sec === '') {                       // keys pasted in the app (More → Google Calendar)
    $q = db()->prepare('SELECT k, v FROM pd_kv WHERE k IN (?, ?)'); $q->execute(['gc_id', 'gc_secret']);
    $kv = []; foreach ($q->fetchAll() as $r) $kv[$r['k']] = (string)$r['v'];
    $id = trim($kv['gc_id'] ?? ''); $sec = trim($kv['gc_secret'] ?? '');
  }
  return ($id !== '' && $sec !== '') ? ['id' => $id, 'secret' => $sec] : null;
}
function gc_redirect(): string {
  $c = cfg();
  if (!empty($c['app_url'])) return rtrim((string)$c['app_url'], '/') . '/api/gcal.php';
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
  $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/api/api.php'))), '/');
  return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/gcal.php';
}
function ensure_gcal(): void {
  static $done = false; if ($done) return;
  $t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
  db()->exec('CREATE TABLE IF NOT EXISTS pd_gcal (studio_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, email VARCHAR(190) NOT NULL DEFAULT \'\', refresh_token TEXT NOT NULL, access_token TEXT NULL, expires_at BIGINT NOT NULL DEFAULT 0, calendar_id VARCHAR(255) NOT NULL DEFAULT \'\', last_sync BIGINT NOT NULL DEFAULT 0, last_error VARCHAR(255) NOT NULL DEFAULT \'\', created_at BIGINT NOT NULL, PRIMARY KEY (studio_id, user_id))' . $t);
  db()->exec('CREATE TABLE IF NOT EXISTS pd_gcal_ev (studio_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, job_id VARCHAR(64) NOT NULL, event_id VARCHAR(255) NOT NULL, h CHAR(40) NOT NULL, PRIMARY KEY (studio_id, user_id, job_id))' . $t);
  $done = true;
}

function gc_doc(int $sid, string $col, string $id): ?array {
  $q = db()->prepare('SELECT data FROM pd_docs WHERE studio_id = ? AND col = ? AND id = ? AND deleted = 0'); $q->execute([$sid, $col, $id]);
  $d = $q->fetchColumn(); if ($d === false) return null;
  $j = json_decode((string)$d, true); return is_array($j) ? $j : null;
}
/** Small HTTPS client. Returns [status, decoded JSON or []]. */
function gc_http(string $method, string $url, ?array $body = null, ?string $token = null, bool $form = false): array {
  $ch = curl_init($url);
  $h = ['Accept: application/json'];
  if ($token) $h[] = 'Authorization: Bearer ' . $token;
  $opt = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8];
  if ($body !== null) {
    if ($form) { $opt[CURLOPT_POSTFIELDS] = http_build_query($body); $h[] = 'Content-Type: application/x-www-form-urlencoded'; }
    else { $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE); $h[] = 'Content-Type: application/json'; }
  }
  $opt[CURLOPT_HTTPHEADER] = $h;
  curl_setopt_array($ch, $opt);
  $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
  return [$code, is_array($j) ? $j : []];
}

function gc_row(int $sid, int $uid): ?array {
  ensure_gcal();
  $q = db()->prepare('SELECT * FROM pd_gcal WHERE studio_id = ? AND user_id = ?'); $q->execute([$sid, $uid]);
  $r = $q->fetch(); return $r ?: null;
}
function gc_save(array $r): void {
  db()->prepare('UPDATE pd_gcal SET access_token = ?, expires_at = ?, calendar_id = ?, last_sync = ?, last_error = ? WHERE studio_id = ? AND user_id = ?')
    ->execute([$r['access_token'], (int)$r['expires_at'], (string)$r['calendar_id'], (int)$r['last_sync'], mb_substr((string)$r['last_error'], 0, 250), (int)$r['studio_id'], (int)$r['user_id']]);
}
/** A fresh access token, refreshing when needed. null = the person must connect again. */
function gc_token(array &$r): ?string {
  if (!empty($r['access_token']) && (int)$r['expires_at'] > now_ms() + 60000) return (string)$r['access_token'];
  $c = gc_cfg(); if (!$c) return null;
  [$code, $j] = gc_http('POST', gc_ep('token'), ['client_id' => $c['id'], 'client_secret' => $c['secret'], 'refresh_token' => $r['refresh_token'], 'grant_type' => 'refresh_token'], null, true);
  if ($code === 200 && !empty($j['access_token'])) {
    $r['access_token'] = (string)$j['access_token']; $r['expires_at'] = now_ms() + 1000 * (int)($j['expires_in'] ?? 3600);
    return $r['access_token'];
  }
  $r['last_error'] = ($j['error'] ?? '') === 'invalid_grant' ? 'Google access was removed. Tap Connect to link it again.' : 'Could not reach Google. Will retry on the next change.';
  return null;
}
function gc_calendar(array &$r, string $tok, int $sid, string $tz): ?string {
  if (!empty($r['calendar_id'])) return (string)$r['calendar_id'];
  $q = db()->prepare('SELECT name FROM pd_studios WHERE id = ?'); $q->execute([$sid]); $name = (string)$q->fetchColumn();
  [$code, $j] = gc_http('POST', gc_ep('api') . '/calendars', ['summary' => 'Production Desk – ' . $name, 'description' => 'Bookings from Production Desk. Changes here are not copied back to the app.', 'timeZone' => $tz], $tok);
  if ($code === 200 && !empty($j['id'])) {
    $r['calendar_id'] = (string)$j['id'];
    db()->prepare('DELETE FROM pd_gcal_ev WHERE studio_id = ? AND user_id = ?')->execute([$sid, (int)$r['user_id']]);
    return $r['calendar_id'];
  }
  $r['last_error'] = $code === 403 ? 'Calendar permission was not given. Tap Connect and allow calendar access.' : 'Could not create the calendar in Google (error ' . $code . ').';
  return null;
}

/** Google event for a job as this person may see it, or null when it should not be in their calendar. */
function gc_event_for(array $j, string $jobId, string $tz, bool $isCrew): ?array {
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($j['date'] ?? ''))) return null;
  $status = (string)($j['status'] ?? '');
  if (in_array($status, ['Lost', 'Cancelled'], true)) return null;
  $start = (string)$j['date'];
  $end = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($j['endDate'] ?? '')) && $j['endDate'] >= $start ? (string)$j['endDate'] : $start;
  $mins = function ($t): ?int { if (!is_string($t) || !preg_match('/^(\d{1,2}):(\d{2})/', $t, $m)) return null; $v = (int)$m[1] * 60 + (int)$m[2]; return $v < 1440 ? $v : null; };
  $sm = $mins($j['time'] ?? null);
  if ($sm === null) {
    $e = (new DateTime($end . ' 12:00', new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
    $when = ['start' => ['date' => $start], 'end' => ['date' => $e]];
  } else {
    $zone = new DateTimeZone($tz); $em = $mins($j['endTime'] ?? null);
    $s = (new DateTime($start . ' 00:00', $zone))->modify("+$sm minutes");
    $e = ($em !== null && ($em > $sm || $end > $start)) ? (new DateTime($end . ' 00:00', $zone))->modify("+$em minutes") : (new DateTime($end . ' 00:00', $zone))->modify('+' . ($sm + 240) . ' minutes');
    $when = ['start' => ['dateTime' => $s->format('Y-m-d\TH:i:s'), 'timeZone' => $tz], 'end' => ['dateTime' => $e->format('Y-m-d\TH:i:s'), 'timeZone' => $tz]];
  }
  $tentative = in_array($status, ['Enquiry', 'Quoted'], true);
  $crew = [];
  foreach ((array)($j['crew'] ?? []) as $c) if (is_array($c) && !empty($c['n'])) $crew[] = (string)$c['n'] . (!empty($c['role']) ? ' – ' . $c['role'] : (!empty($c['r']) ? ' – ' . $c['r'] : ''));
  $desc = implode("\n", array_filter([
    !empty($j['client']) ? 'Client: ' . $j['client'] . (!$isCrew && !empty($j['phone']) ? ' (' . $j['phone'] . ')' : '') : '',
    !empty($j['type']) ? 'Type: ' . $j['type'] : '',
    $status !== '' ? 'Status: ' . $status : '',
    !empty($j['myRole']) ? 'Your role: ' . $j['myRole'] : '',
    $crew ? 'Crew: ' . implode(', ', $crew) : '',
    !empty($j['notes']) ? 'Notes: ' . $j['notes'] : '',
    '— Added by Production Desk',
  ]));
  $ev = $when + [
    'summary' => ($tentative ? '(Tentative) ' : '') . (string)($j['title'] ?? 'Shoot'),
    'description' => $desc,
    'status' => $tentative ? 'tentative' : 'confirmed',
    'extendedProperties' => ['private' => ['pdJob' => $jobId]],
  ];
  if (!empty($j['location'])) $ev['location'] = (string)$j['location'];
  return $ev;
}

/**
 * Bring one person's Google calendar in line with the given jobs.
 * $jobs: jobId => job array, or null when the job was deleted. $full = also remove events for jobs not listed.
 */
function gc_sync_user(array $r, array $jobs, bool $full = false): array {
  $sid = (int)$r['studio_id']; $uid = (int)$r['user_id']; $n = ['added' => 0, 'updated' => 0, 'removed' => 0, 'same' => 0];
  $q = db()->prepare('SELECT role FROM pd_members WHERE studio_id = ? AND user_id = ?'); $q->execute([$sid, $uid]); $role = $q->fetchColumn();
  if (!$role) { gc_forget($sid, $uid); return $n; }
  $isCrew = $role === 'crew';
  $settings = gc_doc($sid, 'settings', 'main') ?? []; $tz = studio_tz($settings);
  try { new DateTimeZone($tz); } catch (Throwable $e) { $tz = 'Asia/Bahrain'; }
  $links = $isCrew ? crew_links($sid) : [];
  $r['last_error'] = '';
  $tok = gc_token($r); if (!$tok) { gc_save($r); return $n; }
  $cal = gc_calendar($r, $tok, $sid, $tz); if (!$cal) { gc_save($r); return $n; }

  $q = db()->prepare('SELECT job_id, event_id, h FROM pd_gcal_ev WHERE studio_id = ? AND user_id = ?'); $q->execute([$sid, $uid]);
  $map = []; foreach ($q->fetchAll() as $m) $map[$m['job_id']] = $m;
  if ($full) foreach ($map as $jid => $m) if (!array_key_exists($jid, $jobs)) $jobs[$jid] = null;

  $base = gc_ep('api') . '/calendars/' . rawurlencode($cal) . '/events';
  $setMap = db()->prepare('REPLACE INTO pd_gcal_ev (studio_id, user_id, job_id, event_id, h) VALUES (?,?,?,?,?)');
  $delMap = db()->prepare('DELETE FROM pd_gcal_ev WHERE studio_id = ? AND user_id = ? AND job_id = ?');
  $retried = false;
  foreach ($jobs as $jid => $j) {
    $jid = (string)$jid; $ev = null;
    if (is_array($j)) {
      if ($isCrew) { if (in_array($uid, job_crew_uids($j, $links), true)) $ev = gc_event_for(crew_view($j, $uid, $links), $jid, $tz, true); }
      else $ev = gc_event_for($j, $jid, $tz, false);
    }
    $m = $map[$jid] ?? null;
    if ($ev === null) {
      if ($m) { [$c] = gc_http('DELETE', $base . '/' . rawurlencode($m['event_id']), null, $tok); if ($c < 300 || in_array($c, [404, 410], true)) { $delMap->execute([$sid, $uid, $jid]); $n['removed']++; } }
      continue;
    }
    $h = sha1(json_encode($ev, JSON_UNESCAPED_UNICODE));
    if ($m && $m['h'] === $h) { $n['same']++; continue; }
    $code = 0; $res = [];
    if ($m) {
      [$code, $res] = gc_http('PUT', $base . '/' . rawurlencode($m['event_id']), $ev, $tok);
      if ($code === 200) { $setMap->execute([$sid, $uid, $jid, $m['event_id'], $h]); $n['updated']++; continue; }
    }
    if (!$m || in_array($code, [404, 410], true)) {
      [$code, $res] = gc_http('POST', $base, $ev, $tok);
      if ($code === 404 && !$retried) {            // the whole calendar was deleted in Google – make a new one
        $retried = true; $r['calendar_id'] = '';
        $cal = gc_calendar($r, $tok, $sid, $tz); if (!$cal) break;
        $base = gc_ep('api') . '/calendars/' . rawurlencode($cal) . '/events'; $map = [];
        [$code, $res] = gc_http('POST', $base, $ev, $tok);
      }
      if ($code === 200 && !empty($res['id'])) { $setMap->execute([$sid, $uid, $jid, (string)$res['id'], $h]); $n['added']++; continue; }
    }
    $r['last_error'] = 'Google refused a job (error ' . $code . '). Tap Sync now to retry.';
  }
  $r['last_sync'] = now_ms(); gc_save($r);
  return $n;
}

/** All of a studio's jobs (for a full sync). */
function gc_all_jobs(int $sid): array {
  $q = db()->prepare("SELECT id, data FROM pd_docs WHERE studio_id = ? AND col = 'jobs' AND deleted = 0"); $q->execute([$sid]);
  $out = []; foreach ($q->fetchAll() as $row) { $j = json_decode((string)$row['data'], true); if (is_array($j)) $out[(string)$row['id']] = $j; }
  return $out;
}
function gc_full_sync(int $sid, int $uid): array {
  $r = gc_row($sid, $uid); if (!$r) return [];
  return gc_sync_user($r, gc_all_jobs($sid), true);
}
/** Called after jobs are saved or deleted. */
function gc_jobs_changed(int $sid, array $ids): void {
  if (!gc_cfg() || !$ids) return;
  ensure_gcal();
  $q = db()->prepare('SELECT * FROM pd_gcal WHERE studio_id = ?'); $q->execute([$sid]); $rows = $q->fetchAll();
  if (!$rows) return;
  $jobs = []; foreach (array_unique($ids) as $id) $jobs[(string)$id] = gc_doc($sid, 'jobs', (string)$id);
  foreach ($rows as $r) { try { gc_sync_user($r, $jobs); } catch (Throwable $e) { error_log('[production-desk gcal] ' . $e->getMessage()); } }
}
function gc_forget(int $sid, int $uid): void {
  ensure_gcal();
  db()->prepare('DELETE FROM pd_gcal_ev WHERE studio_id = ? AND user_id = ?')->execute([$sid, $uid]);
  db()->prepare('DELETE FROM pd_gcal WHERE studio_id = ? AND user_id = ?')->execute([$sid, $uid]);
}
/** Disconnect: remove the Production Desk calendar from Google, revoke access, forget tokens. */
function gc_disconnect(int $sid, int $uid): void {
  $r = gc_row($sid, $uid); if (!$r) return;
  try {
    $tok = gc_token($r);
    if ($tok && !empty($r['calendar_id'])) gc_http('DELETE', gc_ep('api') . '/calendars/' . rawurlencode((string)$r['calendar_id']), null, $tok);
    gc_http('POST', gc_ep('revoke'), ['token' => (string)$r['refresh_token']], null, true);
  } catch (Throwable $e) { error_log('[production-desk gcal] ' . $e->getMessage()); }
  gc_forget($sid, $uid);
}
