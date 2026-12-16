<?php
declare(strict_types=1);
/*
 * Production Desk – scheduled notifications. Run every 10 minutes from cPanel → Cron Jobs:
 *   php /home/YOURUSER/public_html/api/cron.php
 * or, if your host only allows web cron:
 *   curl -s "https://yourdomain.com/api/cron.php?key=YOUR_CRON_KEY" > /dev/null
 * Sends: evening-before and 2-hours-before shoot reminders, quote follow-ups,
 * overdue invoices and the morning summary. Each one is sent only once.
 */
require __DIR__ . '/db.php';
require __DIR__ . '/push.php';

if (PHP_SAPI !== 'cli') {
  header('Content-Type: text/plain; charset=utf-8');
  $want = (string)(cfg()['cron_key'] ?? '');
  if ($want === '' || strlen($want) < 16 || !hash_equals($want, (string)($_GET['key'] ?? ''))) { http_response_code(403); exit("Forbidden\n"); }
}
if (function_exists('set_time_limit')) set_time_limit(240);
db()->prepare('INSERT INTO pd_kv (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute(['cron_last', (string)now_ms()]);

// Optional for testing: php cron.php "2026-12-11 19:05"
$fakeNow = PHP_SAPI === 'cli' && isset($argv[1]) ? $argv[1] : null;

$sids = db()->query("SELECT DISTINCT p.studio_id FROM pd_push_subs p JOIN pd_studios s ON s.id = p.studio_id AND s.status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
$sent = 0;
foreach ($sids as $sid) {
  $sid = (int)$sid;
  $q = db()->prepare("SELECT col, id, data FROM pd_docs WHERE studio_id = ? AND deleted = 0 AND (col = 'jobs' OR (col = 'settings' AND id = 'main'))");
  $q->execute([$sid]);
  $settings = []; $jobs = [];
  foreach ($q->fetchAll() as $r) { $d = json_decode((string)$r['data'], true); if (!is_array($d)) continue; if ($r['col'] === 'settings') $settings = $d; else $jobs[$r['id']] = $d; }
  $tz = studio_tz($settings); $zone = new DateTimeZone($tz);
  $now = $fakeNow ? new DateTime($fakeNow, $zone) : new DateTime('now', $zone);
  $today = $now->format('Y-m-d'); $tomorrow = (clone $now)->modify('+1 day')->format('Y-m-d');
  $mins = (int)$now->format('G') * 60 + (int)$now->format('i');
  $daytime = $mins >= 9 * 60 && $mins < 20 * 60;
  $members = studio_member_ids($sid);   // owner, admins, full members – never crew
  $links = crew_links($sid);
  $upcoming = fn(array $j) => !in_array((string)($j['status'] ?? ''), ['Lost', 'Closed', 'Delivered', 'Payment received'], true);
  $daysAgo = function (string $d) use ($now, $zone): ?int { if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return null; $x = new DateTime($d, $zone); return (int)$x->diff(new DateTime($now->format('Y-m-d'), $zone))->format('%r%a'); };

  $todayJobs = []; $owed = 0.0; $owedN = 0; $waiting = 0;
  foreach ($jobs as $id => $j) {
    $title = (string)($j['title'] ?? 'Job'); $url = './#job-' . $id; $date = (string)($j['date'] ?? ''); $status = (string)($j['status'] ?? '');
    $crew = implode(', ', array_filter(array_map(fn($r) => is_array($r) ? (string)($r['n'] ?? '') : '', (array)($j['crew'] ?? []))));
    $tot = job_totals($j);

    if ($upcoming($j) && $status !== 'Enquiry') {
      // Evening before (6 pm – 10 pm the day before)
      $who = array_merge($members, job_crew_uids($j, $links));
      if ($date === $tomorrow && $mins >= 18 * 60 && $mins < 22 * 60 && first_time("eve|$sid|$id|$date"))
        $sent += notify_users($sid, $who, 'reminders', ['title' => 'Tomorrow: ' . $title, 'body' => job_line($j, $tz) . ($crew ? ' · Crew: ' . $crew : ''), 'url' => $url]);
      // Two hours before the call time
      if ($date === $today && preg_match('/^(\d{1,2}):(\d{2})/', (string)($j['time'] ?? ''), $m)) {
        $call = (int)$m[1] * 60 + (int)$m[2];
        if ($mins >= $call - 120 && $mins < $call && first_time("call|$sid|$id|$date"))
          $sent += notify_users($sid, $who, 'reminders', ['title' => 'Call time ' . fmt_time((string)$j['time']) . ': ' . $title, 'body' => implode(' · ', array_filter([(string)($j['location'] ?? ''), $crew ? 'Crew: ' . $crew : '', (string)($j['client'] ?? '')])), 'url' => $url]);
      }
    }
    if ($status !== 'Lost' && $date !== '' && $date <= $today && (($j['endDate'] ?? '') ?: $date) >= $today && $upcoming($j)) $todayJobs[] = $j;

    // Quote sent 3+ days ago with no answer
    if (($j['quoteStatus'] ?? '') === 'Sent' && !in_array($status, ['Lost', 'Closed'], true)) {
      $waiting++;
      $ago = $daysAgo((string)($j['quoteSent'] ?? $j['quoteDate'] ?? ''));
      if ($ago !== null && $ago >= 3 && $daytime && first_time("fu|$sid|$id|" . ($j['quoteNo'] ?? '')))
        $sent += notify_users($sid, $members, 'followups', ['title' => 'Follow up: ' . ($j['client'] ?? $title), 'body' => 'Quote ' . ($j['quoteNo'] ?? '') . " sent $ago days ago, no reply yet · " . fmt_money($tot['total'], $settings), 'url' => $url]);
    }
    // Invoice past its due date – reminds once, then weekly
    if (!empty($j['invoiceNo']) && $status !== 'Lost' && $tot['due'] > 0.0005) {
      $owed += $tot['due']; $owedN++;
      $late = $daysAgo((string)($j['dueDate'] ?? ''));
      if ($late !== null && $late >= 1 && $daytime && first_time("od|$sid|$id|" . intdiv($late - 1, 7)))
        $sent += notify_users($sid, $members, 'overdue', ['title' => 'Payment overdue: ' . ($j['client'] ?? $title), 'body' => 'Invoice ' . $j['invoiceNo'] . ' · ' . fmt_money($tot['due'], $settings) . " due · $late day" . ($late > 1 ? 's' : '') . ' late', 'url' => $url]);
    }
  }

  // Morning summary (7:30 – 10 am), only when there is something to say
  if ($mins >= 7 * 60 + 30 && $mins < 10 * 60 && ($todayJobs || $owedN || $waiting) && first_time("sum|$sid|$today")) {
    usort($todayJobs, fn($a, $b) => strcmp((string)($a['time'] ?? ''), (string)($b['time'] ?? '')));
    $lines = array_map(fn($j) => trim(fmt_time((string)($j['time'] ?? '')) . ' ' . ($j['title'] ?? 'Job')), array_slice($todayJobs, 0, 3));
    if (count($todayJobs) > 3) $lines[] = '+' . (count($todayJobs) - 3) . ' more';
    $extra = array_filter([$owedN ? "$owedN unpaid (" . fmt_money($owed, $settings) . ')' : '', $waiting ? "$waiting quote" . ($waiting > 1 ? 's' : '') . ' waiting' : '']);
    $n = count($todayJobs);
    $sent += notify_users($sid, $members, 'summary', ['title' => $n ? "Today: $n shoot" . ($n > 1 ? 's' : '') : 'Good morning', 'body' => implode(' · ', array_merge($lines, $extra)), 'url' => './#home']);
  }
}
if (random_int(1, 20) === 1) db()->prepare('DELETE FROM pd_sent WHERE at < ?')->execute([now_ms() - 120 * 86400000]);
echo 'ok, studios checked: ' . count($sids) . ", notifications delivered: $sent\n";

// Self-update from GitHub (when set up in the app: More → App updates)
try { require_once __DIR__ . '/update_lib.php'; if ((int)upd_kv_get('upd_check') < now_ms() - 10 * 60000) upd_run(false); } catch (Throwable $e) { error_log('[production-desk update] ' . $e->getMessage()); }
