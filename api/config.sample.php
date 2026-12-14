<?php
// Copy this file to config.php and fill in your database details from cPanel → MySQL Databases.
return [
  'db_host'      => 'localhost',
  'db_port'      => 3306,
  'db_name'      => 'cpaneluser_photodesk',   // full database name, including the cPanel prefix
  'db_user'      => 'cpaneluser_pduser',      // database user, including the cPanel prefix
  'db_pass'      => 'CHANGE_ME',
  'allow_signup' => true,   // false = only people you invite can join; no new studios can sign up
  'session_days' => 60,     // how long a login stays signed in
  'push_subject' => 'mailto:you@yourdomain.com',  // contact address sent with push notifications (use your email)
  'cron_key'     => '',     // only needed for web cron: put a long random text here (20+ letters/numbers)
  // Automatic Google Calendar (optional) – see README → AUTOMATIC GOOGLE CALENDAR
  'google_client_id'     => '',   // ends with .apps.googleusercontent.com
  'google_client_secret' => '',
  'app_url'      => '',     // optional: full app address, e.g. https://yourdomain.com/desk  (only if Google says "redirect_uri_mismatch")
];
