<?php
declare(strict_types=1);
// One-time setup: creates the database tables. Delete this file after it says "Done".
require __DIR__ . '/db.php';
header('Content-Type: text/html; charset=utf-8');
function page(string $title, string $body, bool $ok): void {
  $c = $ok ? '#137a3e' : '#c0261b';
  echo "<!doctype html><meta name=viewport content='width=device-width,initial-scale=1'><title>Production Desk setup</title><body style='font:16px/1.5 system-ui,sans-serif;max-width:620px;margin:40px auto;padding:0 18px;color:#141414'><h1 style='color:$c'>$title</h1>$body</body>";
  exit;
}
if (version_compare(PHP_VERSION, '7.4.0', '<')) page('PHP is too old', '<p>This app needs PHP 7.4 or newer. You have ' . htmlspecialchars(PHP_VERSION) . '. Change it in cPanel → <b>Select PHP Version</b> (or <b>MultiPHP Manager</b>).</p>', false);
foreach (['pdo_mysql', 'json', 'mbstring'] as $ext) if (!extension_loaded($ext)) page('Missing PHP extension', "<p>Turn on the <b>$ext</b> extension in cPanel → Select PHP Version → Extensions.</p>", false);
if (!is_file(__DIR__ . '/config.php')) page('Add your database details first', '<p>Copy <code>api/config.sample.php</code> to <code>api/config.php</code> and fill in the database name, user and password from cPanel → MySQL Databases. Then reload this page.</p>', false);
try { $pdo = db(); } catch (Throwable $e) {
  page('Cannot connect to the database', '<p>Check the database name, user and password in <code>api/config.php</code>, and that the user was added to the database with <b>All Privileges</b>.</p><p style="color:#666;font-size:14px">' . htmlspecialchars($e->getMessage()) . '</p>', false);
}
try { foreach (schema_sql() as $sql) $pdo->exec($sql); } catch (Throwable $e) {
  page('Could not create the tables', '<p style="color:#666;font-size:14px">' . htmlspecialchars($e->getMessage()) . '</p>', false);
}
page('Done – the app is installed', '<ol><li><b>Delete <code>api/install.php</code></b> from your hosting now.</li><li>Open the app: <a href="../">' . htmlspecialchars((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/') . '</a></li><li>Tap <b>Create a studio account</b> to make your login.</li></ol>', true);
