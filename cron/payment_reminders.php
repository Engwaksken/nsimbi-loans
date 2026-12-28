<?php
declare(strict_types=1);

/**
 * Today's payment reminders: SMS to clients whose payment is due soon, Monday's
 * "due this week" email and the late payments email to admins and loan officers.
 *
 * Staff page loads also send them; schedule this so they go out every morning,
 * e.g. in cPanel > Cron Jobs:
 *   0 8 * * * /usr/local/bin/php /home/<account>/public_html/cron/payment_reminders.php
 * or, where only a web address works (needs CRON_KEY in .env):
 *   0 8 * * * wget -q -O /dev/null "https://<site>/cron/payment_reminders.php?key=<CRON_KEY>"
 * Admin > System > Cron Jobs shows the exact commands for this server.
 */
require_once dirname(__DIR__) . '/includes/env.php';
require_once dirname(__DIR__) . '/includes/cron_jobs.php';
$via = cron_authorise();

require_once dirname(__DIR__) . '/includes/database.php';
echo cron_job_run($conn, 'payment_reminders', $via) . "\n";
