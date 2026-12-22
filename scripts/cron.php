<?php
declare(strict_types=1);
/* Cron: process due scheduled campaigns.
   Example (every 5 min):  php /path/to/scripts/cron.php
   If mail is not enabled, due campaigns are queued and marked
   blocked_no_provider — nothing is sent or faked. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require dirname(__DIR__) . '/app/bootstrap.php';
$db = db();
$st = $db->prepare("SELECT id,user_id FROM email_campaigns WHERE status='scheduled' AND scheduled_at <= CURRENT_TIMESTAMP");
$st->execute();
foreach ($st->fetchAll() as $c) {
    $r = process_campaign($db, (int)$c['id'], (int)$c['user_id'], !empty($CONFIG['mail_enabled']), $CONFIG['base_url'] ?? '');
    echo "campaign {$c['id']}: " . json_encode($r) . "\n";
}
// Also drain queued campaigns when mail is enabled
if (!empty($CONFIG['mail_enabled'])) {
    $st = $db->prepare("SELECT id,user_id FROM email_campaigns WHERE status='queued'");
    $st->execute();
    foreach ($st->fetchAll() as $c) {
        $r = process_campaign($db, (int)$c['id'], (int)$c['user_id'], true, $CONFIG['base_url'] ?? '');
        echo "queued campaign {$c['id']}: " . json_encode($r) . "\n";
    }
}
echo "done\n";
