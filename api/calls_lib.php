<?php
declare(strict_types=1);
/*
 * Production Desk – Exposing calls.
 * A freelancer on a job's crew can be sent an "exposing call": date, time, place and the role needed.
 * It always goes by WhatsApp from the phone. If the freelancer's crew card has an email that belongs to a
 * Production Desk login on this server, the call also appears in their app (More → Exposing calls) and
 * they get a notification. No prices, payments or client details are ever included.
 * When the job changes, their copy of the call updates; removing them or cancelling the job cancels it.
 */

function ensure_calls(): void {
  static $done = false; if ($done) return;
  db()->exec('CREATE TABLE IF NOT EXISTS pd_calls (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, from_sid INT UNSIGNED NOT NULL, job_id VARCHAR(64) NOT NULL, cid VARCHAR(64) NOT NULL, to_uid INT UNSIGNED NOT NULL, status VARCHAR(12) NOT NULL, data MEDIUMTEXT NOT NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL, UNIQUE KEY one (from_sid, job_id, cid, to_uid), KEY u (to_uid, updated_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
  $done = true;
}
function call_date(string $d): string { $t = strtotime($d . ' 12:00'); return $t ? date('D j M', $t) : $d; }
function call_studio(int $sid): string { $q = db()->prepare('SELECT name FROM pd_studios WHERE id = ?'); $q->execute([$sid]); return (string)$q->fetchColumn(); }

/** What the freelancer sees: when, where and the role. Nothing else. */
function call_view(array $j, array $row, string $from): array {
  return ['title' => (string)($j['title'] ?? 'Shoot'), 'type' => (string)($j['type'] ?? ''), 'date' => (string)($j['date'] ?? ''),
    'endDate' => (string)($j['endDate'] ?? ''), 'time' => (string)($j['time'] ?? ''), 'endTime' => (string)($j['endTime'] ?? ''),
    'location' => (string)($j['location'] ?? ''), 'role' => (string)($row['role'] ?? ''), 'from' => $from];
}
function call_crew_row(?array $job, string $cid): ?array {
  if (!is_array($job)) return null;
  foreach ((array)($job['crew'] ?? []) as $r) if (is_array($r) && (string)($r['cid'] ?? '') === $cid) return $r;
  return null;
}
/** Push to a user in every studio they belong to (their phone subscriptions are per studio). */
function call_notify(int $uid, string $title, string $body): void {
  try {
    $q = db()->prepare('SELECT studio_id FROM pd_members WHERE user_id = ?'); $q->execute([$uid]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $sid) notify_users((int)$sid, [$uid], 'newjobs', ['title' => $title, 'body' => $body, 'url' => './#calls']);
  } catch (Throwable $e) { error_log('[production-desk calls] ' . $e->getMessage()); }
}

/** Send (or re-send) an exposing call in the app. Returns ['in_app' => bool, 'name' => login name]. */
function call_send(int $sid, string $jobId, string $cid): array {
  ensure_calls();
  $q = db()->prepare("SELECT data FROM pd_docs WHERE studio_id = ? AND col = 'jobs' AND id = ? AND deleted = 0"); $q->execute([$sid, $jobId]);
  $job = json_decode((string)($q->fetchColumn() ?: 'null'), true);
  $row = call_crew_row($job, $cid); if (!$row) fail('This person is not on the job any more');
  $q = db()->prepare("SELECT data FROM pd_docs WHERE studio_id = ? AND col = 'crew' AND id = ? AND deleted = 0"); $q->execute([$sid, $cid]);
  $crew = json_decode((string)($q->fetchColumn() ?: '{}'), true) ?: [];
  $email = strtolower(trim((string)($crew['email'] ?? '')));
  if ($email === '') return ['in_app' => false, 'name' => ''];
  $q = db()->prepare('SELECT id, name FROM pd_users WHERE email = ?'); $q->execute([$email]); $u = $q->fetch();
  if (!$u) return ['in_app' => false, 'name' => ''];
  $from = call_studio($sid); $v = call_view($job, $row, $from); $t = now_ms();
  db()->prepare('INSERT INTO pd_calls (from_sid, job_id, cid, to_uid, status, data, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE status = VALUES(status), data = VALUES(data), updated_at = VALUES(updated_at)')
    ->execute([$sid, $jobId, $cid, (int)$u['id'], 'active', json_encode($v, JSON_UNESCAPED_UNICODE), $t, $t]);
  call_notify((int)$u['id'], 'Exposing call from ' . $from, $v['title'] . ($v['date'] ? ' · ' . call_date($v['date']) : '') . ($v['role'] ? ' · ' . $v['role'] : ''));
  return ['in_app' => true, 'name' => (string)$u['name']];
}

/** After a job is saved or deleted: keep the freelancers' copies in step. Returns pushes to send later. */
function calls_sync_job(int $sid, string $jobId, ?array $job): array {
  ensure_calls();
  $q = db()->prepare('SELECT * FROM pd_calls WHERE from_sid = ? AND job_id = ?'); $q->execute([$sid, $jobId]);
  $rows = $q->fetchAll(); if (!$rows) return [];
  $live = is_array($job) && ($job['status'] ?? '') !== 'Lost' && !empty($job['date']);
  $from = call_studio($sid); $out = []; $t = now_ms();
  foreach ($rows as $c) {
    $row = $live ? call_crew_row($job, (string)$c['cid']) : null;
    if (!$row) {
      if ($c['status'] === 'cancelled') continue;
      db()->prepare('UPDATE pd_calls SET status = ?, updated_at = ? WHERE id = ?')->execute(['cancelled', $t, $c['id']]);
      $old = json_decode((string)$c['data'], true) ?: [];
      $out[] = [(int)$c['to_uid'], 'Call cancelled by ' . $from, (string)($old['title'] ?? 'Shoot') . ' is no longer needed'];
      continue;
    }
    $json = json_encode(call_view($job, $row, $from), JSON_UNESCAPED_UNICODE);
    if ($json === $c['data'] && $c['status'] === 'active') continue;
    db()->prepare('UPDATE pd_calls SET status = ?, data = ?, updated_at = ? WHERE id = ?')->execute(['active', $json, $t, $c['id']]);
    $out[] = [(int)$c['to_uid'], 'Call updated by ' . $from, (string)($job['title'] ?? 'Shoot') . (!empty($job['date']) ? ' · ' . call_date((string)$job['date']) : '')];
  }
  return $out;
}

/** Calls sent to this login, newest first. */
function calls_for_user(int $uid): array {
  ensure_calls();
  $q = db()->prepare('SELECT id, status, data, updated_at FROM pd_calls WHERE to_uid = ? ORDER BY updated_at DESC LIMIT 100'); $q->execute([$uid]);
  return array_map(fn($r) => ['id' => (int)$r['id'], 'status' => $r['status'], 'updated' => (int)$r['updated_at'], 'v' => json_decode((string)$r['data'], true)], $q->fetchAll());
}
