<?php
declare(strict_types=1);
/*
 * Production Desk – private calendar feed (iCalendar).
 * Google Calendar, Apple Calendar and Outlook subscribe to:  api/ical.php?k=<private key>
 * Owners and team members get every booking; crew get only their own jobs.
 * Prices, payments, quotes and invoices are never included.
 */
require __DIR__ . '/db.php';
require __DIR__ . '/push.php';

function feed_fail(int $code, string $msg): void {
  http_response_code($code); header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store'); echo $msg; exit;
}

$k = (string)($_GET['k'] ?? '');
if (!preg_match('/^[a-f0-9]{48}$/', $k)) feed_fail(404, 'Calendar not found');

try {
  ensure_feeds();
  $q = db()->prepare('SELECT f.studio_id, f.user_id, m.role, st.name FROM pd_feeds f JOIN pd_members m ON m.studio_id = f.studio_id AND m.user_id = f.user_id JOIN pd_studios st ON st.id = f.studio_id WHERE f.token_hash = ? AND st.status = ?');
  $q->execute([hash('sha256', $k), 'active']);
  $F = $q->fetch();
} catch (Throwable $e) { feed_fail(500, 'Calendar is not available right now'); }
if (!$F) feed_fail(404, 'Calendar not found');

$sid = (int)$F['studio_id']; $uid = (int)$F['user_id']; $isCrew = $F['role'] === 'crew';

$q = db()->prepare("SELECT data FROM pd_docs WHERE studio_id = ? AND col = 'settings' AND id = 'main' AND deleted = 0"); $q->execute([$sid]);
$settings = json_decode((string)($q->fetchColumn() ?: '{}'), true); if (!is_array($settings)) $settings = [];
$tzName = (string)($settings['tz'] ?? 'Asia/Bahrain');
try { $tz = new DateTimeZone($tzName); } catch (Throwable $e) { $tzName = 'Asia/Bahrain'; $tz = new DateTimeZone($tzName); }
$utc = new DateTimeZone('UTC');

$q = db()->prepare("SELECT id, data, updated_at FROM pd_docs WHERE studio_id = ? AND col = 'jobs' AND deleted = 0"); $q->execute([$sid]);
$rows = $q->fetchAll();
$links = $isCrew ? crew_links($sid) : [];

$isDate = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
$mins = function ($t): ?int { if (!is_string($t) || !preg_match('/^(\d{1,2}):(\d{2})/', $t, $m)) return null; $v = (int)$m[1] * 60 + (int)$m[2]; return $v >= 0 && $v < 1440 ? $v : null; };
$cut = (new DateTime('now', $tz))->modify('-60 days')->format('Y-m-d');

function ics_text(string $s): string { return str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ["\\\\", '\\;', '\\,', '\\n', '\\n', '\\n'], $s); }
function ics_fold(string $line): string {
  $out = []; $cur = '';
  foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
    if (strlen($cur . $ch) > 74) { $out[] = $cur; $cur = ' ' . $ch; } else $cur .= $ch;
  }
  $out[] = $cur; return implode("\r\n", $out);
}

$name = (string)$F['name'];
$L = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Production Desk//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
  'X-WR-CALNAME:' . ics_text(($isCrew ? 'My shoots – ' : '') . $name), 'X-WR-TIMEZONE:' . $tzName,
  'REFRESH-INTERVAL;VALUE=DURATION:PT1H', 'X-PUBLISHED-TTL:PT1H'];
$stamp = gmdate('Ymd\THis\Z');

foreach ($rows as $r) {
  $j = json_decode((string)$r['data'], true);
  if (!is_array($j) || !$isDate($j['date'] ?? null)) continue;
  if ($isCrew) {
    if (!in_array($uid, job_crew_uids($j, $links), true)) continue;
    $j = crew_view($j, $uid, $links);
  }
  $status = (string)($j['status'] ?? '');
  if (in_array($status, ['Lost', 'Cancelled'], true)) continue;
  $start = (string)$j['date'];
  $end = $isDate($j['endDate'] ?? null) && $j['endDate'] >= $start ? (string)$j['endDate'] : $start;
  if ($end < $cut) continue;

  $sm = $mins($j['time'] ?? null);
  if ($sm === null) {
    $dt = ['DTSTART;VALUE=DATE:' . str_replace('-', '', $start), 'DTEND;VALUE=DATE:' . (new DateTime($end, $utc))->modify('+1 day')->format('Ymd')];
  } else {
    $em = $mins($j['endTime'] ?? null);
    $s = new DateTime($start . ' 00:00', $tz); $s->modify("+$sm minutes");
    if ($em !== null && ($em > $sm || $end > $start)) { $e = new DateTime($end . ' 00:00', $tz); $e->modify("+$em minutes"); }
    else { $e = new DateTime($end . ' 00:00', $tz); $e->modify('+' . ($sm + 240) . ' minutes'); }
    $dt = ['DTSTART:' . $s->setTimezone($utc)->format('Ymd\THis\Z'), 'DTEND:' . $e->setTimezone($utc)->format('Ymd\THis\Z')];
  }

  $tentative = in_array($status, ['Enquiry', 'Quoted'], true);
  $crew = [];
  foreach ((array)($j['crew'] ?? []) as $c) if (is_array($c) && !empty($c['n'])) $crew[] = (string)$c['n'] . (!empty($c['role']) ? ' – ' . $c['role'] : (!empty($c['r']) ? ' – ' . $c['r'] : ''));
  $desc = array_filter([
    !empty($j['client']) ? 'Client: ' . $j['client'] . (!$isCrew && !empty($j['phone']) ? ' (' . $j['phone'] . ')' : '') : '',
    !empty($j['type']) ? 'Type: ' . $j['type'] : '',
    $status !== '' ? 'Status: ' . $status : '',
    !empty($j['myRole']) ? 'Your role: ' . $j['myRole'] : '',
    $crew ? 'Crew: ' . implode(', ', $crew) : '',
    !empty($j['notes']) ? 'Notes: ' . $j['notes'] : '',
    '— Production Desk',
  ]);

  $L[] = 'BEGIN:VEVENT';
  $L[] = 'UID:' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)$r['id']) . '@production-desk';
  $L[] = 'DTSTAMP:' . $stamp;
  $L[] = 'LAST-MODIFIED:' . gmdate('Ymd\THis\Z', (int)floor((int)$r['updated_at'] / 1000));
  foreach ($dt as $x) $L[] = $x;
  $L[] = 'SUMMARY:' . ics_text(($tentative ? '(Tentative) ' : '') . (string)($j['title'] ?? 'Shoot'));
  $L[] = 'DESCRIPTION:' . ics_text(implode("\n", $desc));
  if (!empty($j['location'])) $L[] = 'LOCATION:' . ics_text((string)$j['location']);
  $L[] = 'STATUS:' . ($tentative ? 'TENTATIVE' : 'CONFIRMED');
  $L[] = 'TRANSP:OPAQUE';
  $L[] = 'END:VEVENT';
}
$L[] = 'END:VCALENDAR';

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: inline; filename="production-desk.ics"');
header('Cache-Control: private, max-age=300');
header('X-Content-Type-Options: nosniff');
echo implode("\r\n", array_map('ics_fold', $L)) . "\r\n";
