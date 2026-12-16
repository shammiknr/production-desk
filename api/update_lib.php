<?php
declare(strict_types=1);
/*
 * Production Desk – self-update from GitHub.
 * The server downloads the newest version of the app from a private GitHub repository and copies it
 * over the app's files. api/config.php, api/install.lock and anything not in the repository are never
 * touched, and nothing is deleted. Only the server admin (the first account created on this server)
 * can set the GitHub key. Owners and admins trigger a quiet check when they open the app.
 */

const UPD_SKIP = ['.gitignore', '.cpanel.yml', 'api/config.php', 'api/install.lock'];

function upd_kv_get(string $k): string {
  $q = db()->prepare('SELECT v FROM pd_kv WHERE k = ?'); $q->execute([$k]); return (string)($q->fetchColumn() ?: '');
}
function upd_kv_set(string $k, string $v): void {
  db()->prepare('INSERT INTO pd_kv (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$k, $v]);
}
function upd_is_server_admin(int $uid): bool {
  $q = db()->query('SELECT MIN(id) FROM pd_users'); return (int)$q->fetchColumn() === $uid;
}
function upd_repo(): string {
  $r = upd_kv_get('upd_repo'); if ($r === '') $r = (string)(cfg()['update_repo'] ?? ''); return $r;
}
function upd_token(): string {
  $t = upd_kv_get('upd_token'); if ($t === '') $t = (string)(cfg()['github_token'] ?? ''); return $t;
}
function upd_app_version(): string {
  $s = @file_get_contents(dirname(__DIR__) . '/sw.js');
  return ($s && preg_match("/VERSION\\s*=\\s*'([^']+)'/", $s, $m)) ? $m[1] : '';
}
function upd_status(): array {
  return ['repo' => upd_repo(), 'has_token' => upd_token() !== '', 'version' => upd_app_version(),
          'sha' => substr(upd_kv_get('upd_sha'), 0, 7), 'last_check' => (int)upd_kv_get('upd_check'),
          'last_update' => (int)upd_kv_get('upd_at'), 'error' => upd_kv_get('upd_err'), 'message' => upd_kv_get('upd_msg'),
          'zip' => class_exists('ZipArchive')];
}

function upd_get(string $url, string $tok, ?string $saveTo = null): array {
  $mock = getenv('PD_GITHUB_API'); if ($mock) $url = str_replace('https://api.github.com', rtrim($mock, '/'), $url);   // test servers only
  $ch = curl_init($url);
  $h = ['Accept: application/vnd.github+json', 'User-Agent: production-desk-updater', 'X-GitHub-Api-Version: 2022-11-28'];
  if ($tok !== '') $h[] = 'Authorization: Bearer ' . $tok;
  $opt = [CURLOPT_HTTPHEADER => $h, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 90, CURLOPT_CONNECTTIMEOUT => 10];
  $fp = null;
  if ($saveTo) { $fp = fopen($saveTo, 'wb'); $opt[CURLOPT_FILE] = $fp; } else $opt[CURLOPT_RETURNTRANSFER] = true;
  curl_setopt_array($ch, $opt);
  $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
  if ($fp) fclose($fp);
  return [$code, $saveTo ? '' : (is_string($body) ? $body : ''), $err];
}

/**
 * Check GitHub and install a newer version. $force re-installs even when nothing changed.
 * Returns ['status' => current|updated|error|skipped, ...].
 */
function upd_run(bool $force = false): array {
  $repo = upd_repo(); $tok = upd_token();
  if ($repo === '' || $tok === '') return ['status' => 'skipped', 'message' => 'Automatic updates are not set up'];
  if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) return ['status' => 'error', 'message' => 'Repository name looks wrong'];
  $lock = (int)upd_kv_get('upd_lock');
  if ($lock > now_ms() - 120000) return ['status' => 'skipped', 'message' => 'An update is already running'];
  upd_kv_set('upd_lock', (string)now_ms()); upd_kv_set('upd_check', (string)now_ms());
  $fail = function (string $m) { upd_kv_set('upd_err', $m); upd_kv_set('upd_lock', '0'); return ['status' => 'error', 'message' => $m]; };

  [$code, $body, $err] = upd_get("https://api.github.com/repos/$repo/commits/main", $tok);
  if ($code === 401) return $fail('GitHub key was refused. Make a new key and paste it again.');
  if ($code === 404) return $fail('GitHub repository not found, or the key has no access to it.');
  if ($code !== 200) return $fail('Could not reach GitHub (' . ($code ?: $err) . ').');
  $c = json_decode($body, true); $sha = (string)($c['sha'] ?? ''); $msg = strtok((string)($c['commit']['message'] ?? ''), "\n");
  if ($sha === '') return $fail('GitHub answered without a version.');
  if (!$force && $sha === upd_kv_get('upd_sha')) { upd_kv_set('upd_err', ''); upd_kv_set('upd_lock', '0'); return ['status' => 'current', 'message' => 'Already up to date']; }
  if (!class_exists('ZipArchive')) return $fail('Your server is missing the PHP "zip" extension. Ask your host to enable it.');

  $tmp = tempnam(sys_get_temp_dir(), 'pdu');
  [$code, , $err] = upd_get("https://api.github.com/repos/$repo/zipball/$sha", $tok, $tmp);
  if ($code !== 200 || filesize($tmp) < 1000) { @unlink($tmp); return $fail('Download failed (' . ($code ?: $err) . ').'); }

  $zip = new ZipArchive();
  if ($zip->open($tmp) !== true) { @unlink($tmp); return $fail('The download was damaged. Try again.'); }
  $root = dirname(__DIR__); $staged = [];
  try {
    for ($i = 0; $i < $zip->numFiles; $i++) {
      $name = (string)$zip->getNameIndex($i);
      $rel = preg_replace('#^[^/]+/#', '', $name);                    // drop GitHub's top folder
      if ($rel === '' || substr($rel, -1) === '/') continue;
      if (in_array($rel, UPD_SKIP, true) || strpos($rel, '..') !== false || !preg_match('#^[A-Za-z0-9._/-]+$#', $rel) || $rel[0] === '/') continue;
      $data = $zip->getFromIndex($i); if ($data === false) throw new RuntimeException('Could not read ' . $rel);
      $dest = $root . '/' . $rel; $dir = dirname($dest);
      if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new RuntimeException('Cannot create folder ' . dirname($rel));
      $part = $dest . '.pdnew';
      if (@file_put_contents($part, $data) === false) throw new RuntimeException('Cannot write ' . $rel . ' (check folder permissions)');
      $staged[$part] = $dest;
    }
    $zip->close(); @unlink($tmp);
    if (!isset($staged[$root . '/index.html.pdnew'])) throw new RuntimeException('The download has no index.html');
    foreach ($staged as $part => $dest) if (!@rename($part, $dest)) throw new RuntimeException('Cannot replace ' . substr($dest, strlen($root) + 1));
  } catch (Throwable $e) {
    foreach (array_keys($staged) as $part) @unlink($part);
    @unlink($tmp);
    return $fail($e->getMessage());
  }
  if (function_exists('opcache_reset')) @opcache_reset();
  upd_kv_set('upd_sha', $sha); upd_kv_set('upd_at', (string)now_ms()); upd_kv_set('upd_msg', $msg); upd_kv_set('upd_err', ''); upd_kv_set('upd_lock', '0');
  return ['status' => 'updated', 'message' => $msg, 'files' => count($staged), 'version' => upd_app_version()];
}
