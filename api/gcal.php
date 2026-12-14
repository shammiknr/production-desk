<?php
declare(strict_types=1);
/* Production Desk – Google sign-in comes back here, then returns to the app. */
require __DIR__ . '/db.php';
require __DIR__ . '/push.php';
require __DIR__ . '/gcal_lib.php';

function gc_back(string $app, string $flag): void {
  header('Cache-Control: no-store');
  header('Location: ' . $app . (strpos($app, '?') === false ? '?' : '&') . 'gc=' . $flag . '#gcal', true, 302);
}

$state = (string)($_GET['state'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/', $state)) { http_response_code(400); exit('Link expired. Go back to the app and tap Connect again.'); }
$k = 'gs_' . $state;
$q = db()->prepare('SELECT v FROM pd_kv WHERE k = ?'); $q->execute([$k]);
$st = json_decode((string)($q->fetchColumn() ?: ''), true);
db()->prepare('DELETE FROM pd_kv WHERE k = ?')->execute([$k]);              // one use only
if (!is_array($st) || (int)($st['exp'] ?? 0) < now_ms()) { http_response_code(400); exit('Link expired. Go back to the app and tap Connect again.'); }
$app = (string)$st['app']; $sid = (int)$st['sid']; $uid = (int)$st['uid'];

if (!empty($_GET['error']) || empty($_GET['code'])) { gc_back($app, 'cancel'); exit; }
$c = gc_cfg(); if (!$c) { gc_back($app, 'off'); exit; }

[$code, $j] = gc_http('POST', gc_ep('token'), ['code' => (string)$_GET['code'], 'client_id' => $c['id'], 'client_secret' => $c['secret'], 'redirect_uri' => gc_redirect(), 'grant_type' => 'authorization_code'], null, true);
if ($code !== 200 || empty($j['access_token'])) { gc_back($app, 'fail'); exit; }
if (strpos(' ' . (string)($j['scope'] ?? '') . ' ', 'calendar.app.created') === false) { gc_back($app, 'noscope'); exit; }

$email = '';
$parts = explode('.', (string)($j['id_token'] ?? ''));
if (count($parts) === 3) { $p = json_decode(b64u_dec($parts[1]), true); if (is_array($p)) $email = mb_substr((string)($p['email'] ?? ''), 0, 190); }

ensure_gcal();
$old = gc_row($sid, $uid);
$refresh = (string)($j['refresh_token'] ?? ($old['refresh_token'] ?? ''));
if ($refresh === '') { gc_back($app, 'fail'); exit; }
db()->prepare('INSERT INTO pd_gcal (studio_id, user_id, email, refresh_token, access_token, expires_at, calendar_id, last_sync, last_error, created_at) VALUES (?,?,?,?,?,?,?,0,\'\',?)
               ON DUPLICATE KEY UPDATE email = VALUES(email), refresh_token = VALUES(refresh_token), access_token = VALUES(access_token), expires_at = VALUES(expires_at), last_error = \'\'')
  ->execute([$sid, $uid, $email, $refresh, (string)$j['access_token'], now_ms() + 1000 * (int)($j['expires_in'] ?? 3600), (string)($old['calendar_id'] ?? ''), now_ms()]);

// Back to the app straight away; copy the jobs into Google after the page has gone.
gc_back($app, 'ok');
header('Content-Length: 0'); header('Connection: close');
ignore_user_abort(true);
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
else { @ob_end_flush(); flush(); }
try { gc_full_sync($sid, $uid); } catch (Throwable $e) { error_log('[production-desk gcal] ' . $e->getMessage()); }
