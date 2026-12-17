PRODUCTION DESK – SETUP ON YOUR HOSTING (cPanel)
=================================================

What you need
- A hosting plan with cPanel, PHP 7.4 or newer (8.x recommended) and MySQL / MariaDB.
- A domain or subdomain with SSL (https). cPanel's free AutoSSL is fine.

Takes about 15 minutes.


STEP 1 – Create the database
1. cPanel → "MySQL Database Wizard" (or "MySQL Databases").
2. Create a database, e.g. "photodesk". cPanel adds a prefix: it becomes something like  myuser_photodesk
3. Create a database user with a strong password, e.g.  myuser_pduser
4. Add the user to the database and tick "ALL PRIVILEGES".
5. Write down: database name, user name, password (all with the prefix).


STEP 2 – Upload the files
1. cPanel → "File Manager" → open  public_html
   - To run the app on its own subdomain (e.g. desk.yourdomain.com), open that subdomain's folder instead.
   - Or make a folder such as  public_html/desk  to run it at yourdomain.com/desk
2. Click "Upload" and choose  production-desk-hosted.zip
3. Back in File Manager, right-click the zip → "Extract". You should see index.html, api, icons, lib, sw.js …
   (Turn on "Show Hidden Files" in File Manager settings to see the two .htaccess files – keep them.)
4. Delete the zip.


STEP 3 – Add your database details
1. Open the  api  folder.
2. Right-click  config.sample.php → Copy → name the copy  config.php
3. Right-click  config.php → Edit. Fill in db_name, db_user and db_pass from Step 1. Save.


STEP 4 – Create the tables
1. In your browser open:  https://yourdomain.com/desk/api/install.php
   (use your own domain/folder)
2. It should say "Done – the app is installed".
   If it shows an error, it tells you what to fix (PHP version, database password, etc.).
3. IMPORTANT: delete  api/install.php  from File Manager afterwards.
   (Alternative if install.php won't run: phpMyAdmin → your database → Import → api/schema.sql)


STEP 5 – Turn on HTTPS
1. cPanel → "SSL/TLS Status" → make sure your domain has a certificate (run AutoSSL if not).
2. Edit the  .htaccess  file in the app folder and remove the # in front of the last 3 lines.
   This forces https, which phones need to install the app and use it offline.


STEP 6 – Start using it
1. Open  https://yourdomain.com/desk/
2. Tap "Create a studio account" – this makes you the owner.
3. Invite people: More → Team → Invite → choose their access → send the link on WhatsApp.
   Each link works once, for 7 days. They create their own login.
   - Full access (e.g. your partner): all jobs, clients and money.
   - Admin: full access, and can invite and remove people.
   - Crew: ONLY the jobs they are put on – date, call time, place, crew, kit and notes.
     No prices, quotes, invoices, payments, expenses, clients or other jobs. The server
     removes all of that before anything reaches their phone, and blocks them from editing.
4. Link each crew login to their crew card: More → Crew → "New crew logins" → tap → pick their card.
   From then on, every job you put them on appears in their app (and they get alerts for it).
   Anything you type in a job's Notes is visible to the crew on that job.

PUSH NOTIFICATIONS (shoot reminders, new jobs, payments …)
Needs HTTPS (Step 5) and one cron job.

A. Add your email in api/config.php:   'push_subject' => 'mailto:you@yourdomain.com',
   (Push services use it to contact you if something goes wrong. Nothing else is sent there.)

B. Add the cron job – cPanel → "Cron Jobs":
   - Common Settings: "Once Per Ten Minutes (*/10 * * * *)"
   - Command (replace YOURUSER and the folder if you used one):
       php /home/YOURUSER/public_html/api/cron.php > /dev/null 2>&1
     If HostingRaja's panel asks for the PHP path, use  /usr/local/bin/php  instead of  php
   - If your panel only allows a web address for cron, put a long random text in 'cron_key' in
     api/config.php (20+ letters and numbers), then use:
       curl -s "https://yourdomain.com/api/cron.php?key=YOUR_CRON_KEY" > /dev/null
   Without the cron job, instant alerts (new job, changes, assigned, payments) still work;
   only the timed ones (reminders, follow-ups, overdue, morning summary) need it.

C. On each phone: More → Notifications → "Turn on notifications" → Allow.
   - Android: works in Chrome and in the installed app / APK.
   - iPhone: first Add to Home Screen from Safari, open the app from that icon, then turn on (iOS 16.4+).
   - Each person chooses which alerts they want on the same screen. "Send a test" checks it works.

D. Crew get only: shoot reminders, "You're on: …" and job changes for their own jobs.
   Payment, quote, overdue and summary alerts go only to full-access members.

What gets sent, and when (studio time zone, set in Company profile → Currency & numbering):
- Shoot reminder ........ 6–10 pm the evening before, and 2 hours before call time
- Assigned to a job ...... straight away, to the linked team member
- New job / Job changes .. straight away, to everyone except the person who made the change
- Payment received ....... straight away
- Quote follow-up ........ once, 3 days after the quote was sent with no reply (9 am – 8 pm)
- Overdue payment ........ the day after the due date, then once a week (9 am – 8 pm)
- Morning summary ........ between 7:30 and 10 am, only when there is something to report


EXPOSING (share jobs with other studios on this server)
- Each studio has a code on More → Exposing. Give it to studios that want to send you work.
- To send work: Crew → + → Type "Studio" → their code. Then put that studio on a job like any crew member.
- They see it under Exposing → "Offered to you" and tap Accept or Decline. Accepted jobs go into their jobs
  and calendar (and their Google Calendar sync), with their own crew and kit. No prices are ever shared.
- Changing the job updates their copy; removing them or cancelling/deleting the job cancels their copy.
- Works both ways: they can add your studio with your code.
- Freelancers: Crew → "Invite a freelancer" sends a link. They sign up with their own free studio and you are
  connected both ways automatically (each appears in the other's Crew as a Studio). Crew logins are no longer offered.

AUTOMATIC APP UPDATES (no cPanel, no zip)
- One time, in the app: More → App updates (only the first account created on the server sees it).
  Paste a GitHub fine-grained key with "Contents: Read-only" access to the production-desk repository.
- After that the server checks GitHub when an owner/admin opens the app (every 15 minutes at most) and
  also from the reminder cron job, downloads new versions and installs them. The app then reloads itself.
- api/config.php, api/install.lock and your data are never changed. Nothing is deleted.
- Needs the PHP "zip" extension (on by default at most hosts).
- cPanel → Git Version Control → Deploy HEAD Commit still works too, as a backup.

AUTOMATIC GOOGLE CALENDAR (jobs go into Google the moment they are saved)
This needs a free "OAuth client" from Google. You do it once, for the whole app (about 15 minutes).
1. Open https://console.cloud.google.com and sign in with the Google account that will own the app.
   Create a new project, e.g. "Production Desk".
2. Menu → APIs & Services → Library → search "Google Calendar API" → Enable.
3. Menu → Google Auth Platform (also called "OAuth consent screen") → Get started:
   App name "Production Desk", your support email, Audience = External, your contact email → Create.
4. Data access → Add or remove scopes → paste  https://www.googleapis.com/auth/calendar.app.created
   → Add to table → Update → Save. (Also tick "openid" and ".../auth/userinfo.email" if listed.)
5. Clients → Create client → Application type "Web application".
   Under "Authorized redirect URIs" add your address + /api/gcal.php, e.g.
       https://fractionbh.com/photographer/api/gcal.php
   (Owners see the exact address in the app: More → Google Calendar, until the keys are added.)
   Create → copy the Client ID and the Client secret.
6. Audience → "Publish app" (In production). If you leave it in Testing, only test users you list can
   connect and Google disconnects everyone after 7 days.
7. EASIER: in the app, More → Google Calendar shows these steps with buttons and lets you paste the two keys there.
   (Or: File Manager → api/config.php → Edit. Add these two lines before the last  ];  and save:)
       'google_client_id'     => 'PASTE-CLIENT-ID.apps.googleusercontent.com',
       'google_client_secret' => 'PASTE-CLIENT-SECRET',
8. In the app: More → Google Calendar → "Connect Google Calendar" → choose the Google account → Allow.
   Until Google reviews the app it shows "Google hasn't verified this app": tap Advanced →
   "Go to Production Desk" → tick the calendar box → Continue. This is normal for a new app.
What happens:
- A calendar called "Production Desk – <studio name>" appears in that Google account.
- New jobs, changes, cancellations and deletions update it within seconds. Lost jobs are removed.
- Owners/team get every booking; crew who connect get only their own jobs. Prices are never sent.
- Each person connects their own Google account. "Sync now" re-checks everything; "Disconnect" removes
  the Production Desk calendar from Google.
- Changes made inside Google Calendar are not copied back into the app.
- To sell the app to other studios without the warning screen, submit the app for Google verification
  (Google Auth Platform → Verification centre). Google asks for a privacy policy page on your domain.
- "redirect_uri_mismatch" from Google? The address in step 5 must match exactly. You can also add
  'app_url' => 'https://fractionbh.com/photographer',  to config.php.

GOOGLE CALENDAR LINK (no Google setup needed; also works with Apple Calendar and Outlook)
- Each person: More → Google Calendar → Copy link → Open Google Calendar → paste under "From URL" → Add calendar.
  Do this once, in a phone browser or on a computer (the Google Calendar app can't add links).
- Bookings, time changes and cancellations then appear by themselves. Google refreshes subscribed calendars every few hours.
- Owners and team members see every booking; crew see only their own jobs. Prices are never included.
- iPhone/Mac: the "subscribe here" link adds the same calendar to Apple Calendar.
- Lost the link or shared it by mistake? Tap "Make a new link" – the old one stops working.
- No re-install is needed after updating: the app creates its calendar table by itself.

MOVE YOUR DATA FROM THE CLAUDE VERSION
1. In the Claude version: More → Download backup. Save the .json file.
2. In the hosted version: More → Restore backup → choose that file → Restore now.
   Jobs, clients, crew, kit and your company profile (logo, VAT, bank) come across.


INSTALL ON PHONES (like an app)
- Android (Chrome): open the site → menu ⋮ → "Install app" / "Add to Home screen".
- iPhone (Safari): open the site → Share → "Add to Home Screen".
It opens full screen with its own icon and keeps working with no signal; changes sync when back online.


SELLING IT TO OTHER STUDIOS
- Anyone who opens the site can create their own studio. Every studio's data is completely separate.
- To stop new sign-ups (only invited people can join), set  'allow_signup' => false  in api/config.php.
- Not built yet: subscription billing, a sales/landing page, password reset by email, an admin panel
  to see all studios. These are the next steps before charging customers.


UPDATING THE APP LATER
1. Upload the new index.html (and any other changed files), replacing the old ones.
2. Edit sw.js and raise the number in  pd-v42  (pd-v43, pd-v44 …) so phones load the new version.
Never replace api/config.php – it holds your database password.


BACKUPS
- cPanel → "Backup" → download a MySQL database backup regularly (or let your host do it).
- Each studio can also download its own backup in the app: More → Download backup.


TROUBLESHOOTING
- "Server is not set up yet": api/config.php is missing (Step 3).
- "Cannot connect to the database": wrong database name/user/password, or the user wasn't given
  ALL PRIVILEGES on the database. Names must include the cPanel prefix.
- "PHP is too old": cPanel → "Select PHP Version" / "MultiPHP Manager" → choose 8.1 or newer.
- Blank page or "Server error": cPanel → "Errors" shows the PHP error log.
- Can't log in after many tries: wait 15 minutes (protection against password guessing).
- No notifications: check the site is https, More → Notifications says "On for this device",
  and "Send a test" arrives. For reminders, open api/cron.php in cPanel's cron log or run it once
  by hand – it prints how many it sent.


FILES
index.html              the app
manifest.webmanifest    app name and icon for phones
sw.js                   offline support and notifications
icons/                  app icons
api/api.php             the server – logins, studios, team, data sync
api/db.php              database connection and table definitions
api/config.sample.php   template for your database details
api/push.php            push notification sender
api/cron.php            timed reminders (run by the cron job)
api/install.php         one-time table setup (delete after use)
api/schema.sql          the same tables for manual import in phpMyAdmin
.htaccess files         security and caching rules
