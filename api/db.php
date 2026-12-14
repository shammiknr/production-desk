<?php
declare(strict_types=1);

function now_ms(): int { return (int)floor(microtime(true) * 1000); }

function cfg(): array {
  static $c = null;
  if ($c === null) {
    $f = __DIR__ . '/config.php';
    if (!is_file($f)) {
      http_response_code(500);
      header('Content-Type: application/json; charset=utf-8');
      echo json_encode(['error' => 'Server is not set up yet: copy api/config.sample.php to api/config.php and add your database details.']);
      exit;
    }
    $c = require $f;
  }
  return $c;
}

function db(): PDO {
  static $p = null;
  if ($p === null) {
    $c = cfg();
    $dsn = 'mysql:host=' . $c['db_host'] . ';port=' . (int)($c['db_port'] ?? 3306) . ';dbname=' . $c['db_name'] . ';charset=utf8mb4';
    $p = new PDO($dsn, $c['db_user'], $c['db_pass'], [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::ATTR_EMULATE_PREPARES => false,
    ]);
  }
  return $p;
}

const FEEDS_SQL = "CREATE TABLE IF NOT EXISTS pd_feeds (token_hash CHAR(64) NOT NULL PRIMARY KEY, token CHAR(48) NOT NULL, studio_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, created_at BIGINT NOT NULL, UNIQUE KEY su (studio_id, user_id))";
/** Calendar feed table – created on first use so older installs need no re-install. */
function ensure_feeds(): void { static $done = false; if (!$done) { db()->exec(FEEDS_SQL . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'); $done = true; } }

function schema_sql(): array {
  $t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
  return [
    "CREATE TABLE IF NOT EXISTS pd_studios (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active', created_at BIGINT NOT NULL)$t",
    "CREATE TABLE IF NOT EXISTS pd_users (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, email VARCHAR(190) NOT NULL, name VARCHAR(120) NOT NULL, pass_hash VARCHAR(255) NOT NULL, created_at BIGINT NOT NULL, UNIQUE KEY uq_email (email))$t",
    "CREATE TABLE IF NOT EXISTS pd_members (studio_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, role VARCHAR(10) NOT NULL, created_at BIGINT NOT NULL, PRIMARY KEY (studio_id, user_id), KEY k_user (user_id))$t",
    "CREATE TABLE IF NOT EXISTS pd_sessions (token_hash CHAR(64) NOT NULL PRIMARY KEY, user_id INT UNSIGNED NOT NULL, studio_id INT UNSIGNED NOT NULL, expires_at BIGINT NOT NULL, created_at BIGINT NOT NULL, KEY k_user (user_id))$t",
    "CREATE TABLE IF NOT EXISTS pd_invites (code_hash CHAR(64) NOT NULL PRIMARY KEY, studio_id INT UNSIGNED NOT NULL, role VARCHAR(10) NOT NULL, created_by INT UNSIGNED NOT NULL, created_at BIGINT NOT NULL, expires_at BIGINT NOT NULL, used_by INT UNSIGNED NULL, used_at BIGINT NULL)$t",
    "CREATE TABLE IF NOT EXISTS pd_docs (studio_id INT UNSIGNED NOT NULL, col VARCHAR(20) NOT NULL, id VARCHAR(64) NOT NULL, data MEDIUMTEXT NULL, updated_at BIGINT NOT NULL, deleted TINYINT(1) NOT NULL DEFAULT 0, updated_by INT UNSIGNED NULL, PRIMARY KEY (studio_id, col, id), KEY k_sync (studio_id, updated_at))$t",
    "CREATE TABLE IF NOT EXISTS pd_attempts (k CHAR(64) NOT NULL, at BIGINT NOT NULL, KEY k_at (k, at))$t",
    "CREATE TABLE IF NOT EXISTS pd_kv (k VARCHAR(50) NOT NULL PRIMARY KEY, v TEXT NOT NULL)$t",
    "CREATE TABLE IF NOT EXISTS pd_push_subs (endpoint_hash CHAR(64) NOT NULL PRIMARY KEY, studio_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, endpoint TEXT NOT NULL, p256dh VARCHAR(200) NOT NULL, auth VARCHAR(100) NOT NULL, ua VARCHAR(120) NULL, created_at BIGINT NOT NULL, last_ok BIGINT NULL, fails INT NOT NULL DEFAULT 0, KEY k_su (studio_id, user_id))$t",
    "CREATE TABLE IF NOT EXISTS pd_prefs (studio_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, prefs TEXT NOT NULL, PRIMARY KEY (studio_id, user_id))$t",
    "CREATE TABLE IF NOT EXISTS pd_sent (k CHAR(64) NOT NULL PRIMARY KEY, at BIGINT NOT NULL, KEY k_at (at))$t",
    FEEDS_SQL . $t,
  ];
}
