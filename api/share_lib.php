<?php
declare(strict_types=1);
/*
 * Production Desk – Exposing: sharing jobs between studios on the same server.
 * A studio can be added as crew (type "Studio") using that studio's code. Assigning that crew member to
 * a job exposes the job to the other studio: they see it on their Exposing page with the role needed,
 * and when they accept, a copy goes into their jobs and calendar. No prices, payments or costs are shared.
 * Changes to the job update their copy; removing them or cancelling the job cancels their copy.
 */

function ensure_shares(): void {
  static $done = false; if ($done) return;
  $t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
  db()->exec('CREATE TABLE IF NOT EXISTS pd_partners (studio_id INT UNSIGNED NOT NULL, partner_id INT UNSIGNED NOT NULL, created_at BIGINT NOT NULL, PRIMARY KEY (studio_id, partner_id))' . $t);
  db()->exec('CREATE TABLE IF NOT EXISTS pd_shares (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, from_sid INT UNSIGNED NOT NULL, to_sid INT UNSIGNED NOT NULL, job_id VARCHAR(64) NOT NULL, status VARCHAR(12) NOT NULL, role VARCHAR(160) NOT NULL DEFAULT \'\', data MEDIUMTEXT NOT NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL, UNIQUE KEY fj (from_sid, to_sid, job_id), KEY t (to_sid, updated_at))' . $t);
  $done = true;
}
function sh_kv(string $k): string { $q = db()->prepare('SELECT v FROM pd_kv WHERE k = ?'); $q->execute([$k]); return (string)($q->fetchColumn() ?: ''); }
function sh_kv_set(string $k, string $v): void { db()->prepare('INSERT INTO pd_kv (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$k, $v]); }
function sh_date(string $d): string { $t = strtotime($d . ' 12:00'); return $t ? date('D j M', $t) : $d; }
function sh_studio_name(int $sid): string { $q = db()->prepare('SELECT name FROM pd_studios WHERE id = ?'); $q->execute([$sid]); return (string)$q->fetchColumn(); }

/** The studio's partner code, e.g. K7MQ-2XPA (made on first use). */
function sh_code(int $sid): string {
  $c = sh_kv('pcodeof:' . $sid); if ($c !== '') return $c;
  $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
  do { $c = ''; for ($i = 0; $i < 8; $i++) $c .= $abc[random_int(0, strlen($abc) - 1)]; $c = substr($c, 0, 4) . '-' . substr($c, 4); }
  while (sh_kv('pcode:' . $c) !== '');
  sh_kv_set('pcode:' . $c, (string)$sid); sh_kv_set('pcodeof:' . $sid, $c);
  return $c;
}
function sh_sid_by_code(string $code): int {
  $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
  if (strlen($code) !== 8) return 0;
  return (int)sh_kv('pcode:' . substr($code, 0, 4) . '-' . substr($code, 4));
}

/** What the other studio sees: no prices, payments, quotes, invoices, costs or client phone. */
function sh_view(array $j, string $role, string $fromName): array {
  $crew = [];
  foreach ((array)($j['crew'] ?? []) as $r) if (is_array($r) && !empty($r['n'])) $crew[] = ['n' => (string)$r['n'], 'role' => (string)($r['role'] ?? '')];
  $kit = []; foreach ((array)($j['gear'] ?? []) as $r) if (is_array($r) && !empty($r['name'])) $kit[] = (string)$r['name'];
  $st = (string)($j['status'] ?? '');
  return ['title' => (string)($j['title'] ?? 'Job'), 'type' => (string)($j['type'] ?? ''), 'client' => (string)($j['client'] ?? ''),
    'date' => (string)($j['date'] ?? ''), 'endDate' => (string)($j['endDate'] ?? ''), 'days' => $j['days'] ?? '',
    'time' => (string)($j['time'] ?? ''), 'endTime' => (string)($j['endTime'] ?? ''), 'location' => (string)($j['location'] ?? ''),
    'notes' => (string)($j['notes'] ?? ''), 'jobStatus' => $st, 'role' => $role, 'crew' => $crew, 'kit' => $kit, 'from' => $fromName];
}

/** The copy that goes into the accepting studio's jobs. Their own crew/kit/notes on it are kept. */
function sh_mirror(array $v, int $shareId, int $fromSid, ?array $old, bool $cancelled): array {
  $core = ['title' => $v['title'], 'type' => $v['type'], 'client' => $v['client'] !== '' ? $v['client'] . ' (via ' . $v['from'] . ')' : 'Via ' . $v['from'],
    'date' => $v['date'], 'endDate' => $v['endDate'], 'days' => $v['days'], 'time' => $v['time'], 'endTime' => $v['endTime'], 'location' => $v['location'],
    'shared' => ['from' => $v['from'], 'sid' => $fromSid, 'share' => $shareId, 'role' => $v['role'], 'notes' => $v['notes'], 'crew' => $v['crew'], 'kit' => $v['kit'], 'cancelled' => $cancelled]];
  $base = $old ?: ['status' => 'Confirmed', 'items' => [], 'vat' => 0, 'pays' => [], 'crew' => [], 'gear' => [], 'exp' => [], 'notes' => '', 'created' => now_ms()];
  $out = array_merge($base, $core);
  if ($cancelled) $out['status'] = 'Lost';
  elseif (($old['status'] ?? '') === 'Lost' && !empty($old['shared']['cancelled'])) $out['status'] = 'Confirmed';
  return $out;
}
function sh_mirror_id(int $shareId): string { return 'x' . $shareId; }
function sh_put_mirror(int $toSid, int $shareId, array $data): void {
  global $SH_TOUCHED;
  put_doc(['sid' => $toSid, 'uid' => 0], 'jobs', sh_mirror_id($shareId), $data);
  $SH_TOUCHED[] = [$toSid, sh_mirror_id($shareId)];
}
function sh_get_mirror(int $toSid, int $shareId): ?array {
  $q = db()->prepare("SELECT data FROM pd_docs WHERE studio_id = ? AND col = 'jobs' AND id = ? AND deleted = 0"); $q->execute([$toSid, sh_mirror_id($shareId)]);
  $d = $q->fetchColumn(); if ($d === false) return null; $j = json_decode((string)$d, true); return is_array($j) ? $j : null;
}

/** Bring the shares of one job in line with its crew. Returns notifications to send: [[sid, type, title, body], …]. */
function sh_sync_job(int $sid, string $jobId, ?array $job): array {
  ensure_shares();
  $q = db()->prepare('SELECT partner_id FROM pd_partners WHERE studio_id = ?'); $q->execute([$sid]);
  $partners = array_flip(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)));
  $targets = [];                                                        // partner sid => role
  $live = is_array($job) && !in_array((string)($job['status'] ?? ''), ['Lost'], true) && !empty($job['date']);
  if ($partners && is_array($job)) {
    $q = db()->prepare("SELECT id, data FROM pd_docs WHERE studio_id = ? AND col = 'crew' AND deleted = 0"); $q->execute([$sid]);
    $link = [];
    foreach ($q->fetchAll() as $r) { $d = json_decode((string)$r['data'], true); if (is_array($d) && !empty($d['linkSid'])) $link[(string)$r['id']] = (int)$d['linkSid']; }
    foreach ((array)($job['crew'] ?? []) as $r) {
      if (!is_array($r)) continue; $p = $link[(string)($r['cid'] ?? '')] ?? 0;
      if ($p && isset($partners[$p]) && $p !== $sid) $targets[$p] = trim(($targets[$p] ?? '') . ((isset($targets[$p]) && $targets[$p] !== '') ? ', ' : '') . (string)($r['role'] ?? ''), ', ');
    }
  }
  $fromName = sh_studio_name($sid); $notes = []; $t = now_ms();
  $q = db()->prepare('SELECT * FROM pd_shares WHERE from_sid = ? AND job_id = ?'); $q->execute([$sid, $jobId]);
  $existing = []; foreach ($q->fetchAll() as $row) $existing[(int)$row['to_sid']] = $row;
  $title = (string)($job['title'] ?? 'Job'); $when = (string)($job['date'] ?? '');
  $label = $title . ($when ? ' · ' . sh_date($when) : '');
  foreach (array_unique(array_merge(array_keys($targets), array_keys($existing))) as $to) {
    $s = $existing[$to] ?? null; $active = $live && isset($targets[$to]);
    if ($active) {
      $role = $targets[$to]; $v = sh_view($job, $role, $fromName); $json = json_encode($v, JSON_UNESCAPED_UNICODE);
      if (!$s) {
        db()->prepare('INSERT INTO pd_shares (from_sid, to_sid, job_id, status, role, data, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)')->execute([$sid, $to, $jobId, 'pending', $role, $json, $t, $t]);
        $notes[] = [$to, 'newjobs', 'New job from ' . $fromName, $label . ($role ? ' · ' . $role : '') . ' – open Exposing to accept'];
        continue;
      }
      $reopen = in_array($s['status'], ['withdrawn', 'cancelled'], true);
      $st = $reopen ? 'pending' : $s['status'];
      if ($s['data'] === $json && $s['role'] === $role && !$reopen) continue;
      db()->prepare('UPDATE pd_shares SET status = ?, role = ?, data = ?, updated_at = ? WHERE id = ?')->execute([$st, $role, $json, $t, $s['id']]);
      if ($reopen) $notes[] = [$to, 'newjobs', 'New job from ' . $fromName, $label . ($role ? ' · ' . $role : '') . ' – open Exposing to accept'];
      elseif ($st === 'accepted') {
        sh_put_mirror($to, (int)$s['id'], sh_mirror($v, (int)$s['id'], $sid, sh_get_mirror($to, (int)$s['id']), false));
        $notes[] = [$to, 'changes', 'Job changed by ' . $fromName, $label];
      }
      continue;
    }
    if (!$s) continue;
    $new = $live ? 'withdrawn' : 'cancelled';
    if ($s['status'] === $new || ($s['status'] === 'cancelled' && $new === 'withdrawn')) continue;
    $was = $s['status'];
    db()->prepare('UPDATE pd_shares SET status = ?, updated_at = ? WHERE id = ?')->execute([$new, $t, $s['id']]);
    if ($was === 'accepted') {
      $v = (json_decode((string)$s['data'], true) ?: []) + ['from' => $fromName];
      sh_put_mirror($to, (int)$s['id'], sh_mirror($v, (int)$s['id'], $sid, sh_get_mirror($to, (int)$s['id']), true));
    }
    if (in_array($was, ['pending', 'accepted'], true)) $notes[] = [$to, 'changes', 'Job cancelled by ' . $fromName, (string)(json_decode((string)$s['data'], true)['title'] ?? 'Job') . ' is no longer needed'];
  }
  return $notes;
}

/** Accept or decline an exposed job. */
function sh_respond(int $toSid, int $id, bool $accept): array {
  ensure_shares();
  $q = db()->prepare('SELECT * FROM pd_shares WHERE id = ? AND to_sid = ?'); $q->execute([$id, $toSid]); $s = $q->fetch();
  if (!$s) fail('This job is no longer shared with you', 404);
  if (in_array($s['status'], ['withdrawn', 'cancelled'], true)) fail('This job was withdrawn by the other studio');
  $new = $accept ? 'accepted' : 'declined';
  db()->prepare('UPDATE pd_shares SET status = ?, updated_at = ? WHERE id = ?')->execute([$new, now_ms(), $id]);
  $v = json_decode((string)$s['data'], true) ?: [];
  $old = sh_get_mirror($toSid, $id);
  if ($accept) sh_put_mirror($toSid, $id, sh_mirror($v, $id, (int)$s['from_sid'], $old, false));
  elseif ($old) sh_put_mirror($toSid, $id, sh_mirror($v, $id, (int)$s['from_sid'], $old, true));
  $me = sh_studio_name($toSid);
  return [[(int)$s['from_sid'], 'changes', $me . ($accept ? ' accepted' : ' declined'), (string)($v['title'] ?? 'Job') . (!empty($v['date']) ? ' · ' . sh_date((string)$v['date']) : '')]];
}

function sh_send(array $notes): void {
  foreach ($notes as [$sid, $type, $title, $body]) {
    try { notify_users((int)$sid, studio_member_ids((int)$sid), $type, ['title' => $title, 'body' => $body, 'url' => './#exposing']); }
    catch (Throwable $e) { error_log('[production-desk share] ' . $e->getMessage()); }
  }
}

/** Link two studios both ways and put each in the other's crew list as a Studio (used by freelancer invites). */
function sh_connect(int $a, int $b): void {
  if ($a === $b || !$a || !$b) return;
  ensure_shares();
  $ins = db()->prepare('INSERT IGNORE INTO pd_partners (studio_id, partner_id, created_at) VALUES (?,?,?)');
  $ins->execute([$a, $b, now_ms()]); $ins->execute([$b, $a, now_ms()]);
  foreach ([[$a, $b], [$b, $a]] as [$owner, $other]) {
    $q = db()->prepare("SELECT data FROM pd_docs WHERE studio_id = ? AND col = 'crew' AND deleted = 0"); $q->execute([$owner]);
    $have = false; foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $d) { $d = json_decode((string)$d, true); if (is_array($d) && (int)($d['linkSid'] ?? 0) === $other) { $have = true; break; } }
    if ($have) continue;
    $name = sh_studio_name($other);
    put_doc(['sid' => $owner, 'uid' => 0], 'crew', 'st' . $other, ['name' => $name, 'role' => 'Freelancer', 'linkSid' => $other, 'linkName' => $name, 'linkCode' => sh_code($other)]);
  }
}

/** Everything the Exposing page needs. */
function sh_overview(int $sid): array {
  ensure_shares();
  $q = db()->prepare('SELECT p.partner_id, s.name FROM pd_partners p JOIN pd_studios s ON s.id = p.partner_id WHERE p.studio_id = ? ORDER BY s.name'); $q->execute([$sid]);
  $partners = array_map(fn($r) => ['sid' => (int)$r['partner_id'], 'name' => (string)$r['name']], $q->fetchAll());
  $q = db()->prepare('SELECT sh.*, s.name AS from_name FROM pd_shares sh JOIN pd_studios s ON s.id = sh.from_sid WHERE sh.to_sid = ? ORDER BY sh.updated_at DESC LIMIT 200'); $q->execute([$sid]);
  $in = array_map(fn($r) => ['id' => (int)$r['id'], 'status' => $r['status'], 'from' => $r['from_name'], 'job' => sh_mirror_id((int)$r['id']), 'updated' => (int)$r['updated_at'], 'v' => json_decode((string)$r['data'], true)], $q->fetchAll());
  $q = db()->prepare('SELECT sh.id, sh.job_id, sh.status, sh.role, sh.updated_at, sh.data, s.name AS to_name, sh.to_sid FROM pd_shares sh JOIN pd_studios s ON s.id = sh.to_sid WHERE sh.from_sid = ? ORDER BY sh.updated_at DESC LIMIT 300'); $q->execute([$sid]);
  $out = array_map(function ($r) { $v = json_decode((string)$r['data'], true) ?: []; return ['id' => (int)$r['id'], 'job' => $r['job_id'], 'status' => $r['status'], 'role' => $r['role'], 'to' => $r['to_name'], 'to_sid' => (int)$r['to_sid'], 'updated' => (int)$r['updated_at'], 'title' => (string)($v['title'] ?? 'Job'), 'date' => (string)($v['date'] ?? '')]; }, $q->fetchAll());
  return ['code' => sh_code($sid), 'partners' => $partners, 'incoming' => $in, 'outgoing' => $out];
}
