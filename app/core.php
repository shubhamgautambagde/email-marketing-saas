<?php
declare(strict_types=1);

/* Core domain logic — testable, no output. */

function plans(): array {
    // SAMPLE pricing/limits only — owner must set real plans before selling.
    return [
        'free'   => ['name'=>'Free (sample)',   'price'=>0,    'subscribers'=>500,   'sends_month'=>1000],
        'growth' => ['name'=>'Growth (sample)', 'price'=>999,  'subscribers'=>5000,  'sends_month'=>25000],
        'pro'    => ['name'=>'Pro (sample)',    'price'=>2999, 'subscribers'=>25000, 'sends_month'=>150000],
    ];
}

function normalize_email(string $email): ?string {
    $email = strtolower(trim($email));
    return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
}

/** Strip scripts, event handlers, javascript: URLs; allow basic formatting tags. */
function sanitize_html(string $html): string {
    $allowed = '<p><br><strong><b><em><i><u><a><ul><ol><li><h1><h2><h3><blockquote><span><div><table><tr><td><th><thead><tbody><img>';
    $html = strip_tags($html, $allowed);
    // Remove event handlers and style attributes
    $html = preg_replace('/\s+on\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
    $html = preg_replace('/\s+style\s*=\s*("[^"]*"|\'[^\']*\')/i', '', $html);
    // Neutralise dangerous URL schemes in href/src
    $html = preg_replace_callback('/\s(href|src)\s*=\s*("([^"]*)"|\'([^\']*)\')/i', function ($m) {
        $url = trim($m[3] !== '' ? $m[3] : ($m[4] ?? ''));
        if (preg_match('/^(javascript|data|vbscript):/i', $url)) return ' ' . $m[1] . '="#"';
        return ' ' . $m[1] . '="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"';
    }, $html);
    return $html;
}

function create_schema_sqlite(PDO $db): void {
    $sql = [
    "CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'user', plan TEXT NOT NULL DEFAULT 'free', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)",
    "CREATE TABLE IF NOT EXISTS lists (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NOT NULL, description TEXT DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)",
    "CREATE TABLE IF NOT EXISTS subscribers (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, email TEXT NOT NULL, name TEXT DEFAULT '', status TEXT NOT NULL DEFAULT 'pending', consent_source TEXT DEFAULT '', consent_at TEXT, token TEXT NOT NULL UNIQUE, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(user_id,email))",
    "CREATE TABLE IF NOT EXISTS list_members (list_id INTEGER NOT NULL, subscriber_id INTEGER NOT NULL, PRIMARY KEY(list_id,subscriber_id))",
    "CREATE TABLE IF NOT EXISTS consent_events (id INTEGER PRIMARY KEY AUTOINCREMENT, subscriber_id INTEGER NOT NULL, event TEXT NOT NULL, source TEXT DEFAULT '', ip TEXT DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)",
    "CREATE TABLE IF NOT EXISTS segments (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NOT NULL, list_id INTEGER, status_filter TEXT DEFAULT 'subscribed', search_term TEXT DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)",
    "CREATE TABLE IF NOT EXISTS email_templates (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NOT NULL, subject TEXT DEFAULT '', html_body TEXT DEFAULT '', text_body TEXT DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)",
    "CREATE TABLE IF NOT EXISTS email_campaigns (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NOT NULL, subject TEXT NOT NULL, from_name TEXT DEFAULT '', from_email TEXT DEFAULT '', template_id INTEGER, list_id INTEGER, html_body TEXT DEFAULT '', text_body TEXT DEFAULT '', status TEXT NOT NULL DEFAULT 'draft', scheduled_at TEXT, sent_at TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)",
    "CREATE TABLE IF NOT EXISTS recipients (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER NOT NULL, subscriber_id INTEGER NOT NULL, email TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'queued', error TEXT DEFAULT '', queued_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, sent_at TEXT, UNIQUE(campaign_id,subscriber_id))",
    "CREATE TABLE IF NOT EXISTS delivery_events (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, recipient_id INTEGER, email TEXT DEFAULT '', event TEXT NOT NULL, detail TEXT DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)",
    "CREATE TABLE IF NOT EXISTS suppressions (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, email TEXT NOT NULL, reason TEXT DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(user_id,email))",
    "CREATE TABLE IF NOT EXISTS webhook_events (id INTEGER PRIMARY KEY AUTOINCREMENT, event_id TEXT NOT NULL UNIQUE, payload TEXT DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)",
    "CREATE TABLE IF NOT EXISTS audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, action TEXT NOT NULL, detail TEXT DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)",
    ];
    foreach ($sql as $s) $db->exec($s);
}

function audit(PDO $db, ?int $userId, string $action, string $detail = ''): void {
    $db->prepare("INSERT INTO audit_logs(user_id,action,detail) VALUES(?,?,?)")->execute([$userId,$action,mb_substr($detail,0,500)]);
}

function create_user(PDO $db, string $name, string $email, string $password): array {
    $email = normalize_email($email);
    if (!$email) return ['ok'=>false,'error'=>'Invalid email address.'];
    if (mb_strlen($password) < 8) return ['ok'=>false,'error'=>'Password must be at least 8 characters.'];
    if (trim($name) === '') return ['ok'=>false,'error'=>'Name is required.'];
    $st = $db->prepare("SELECT id FROM users WHERE email=?"); $st->execute([$email]);
    if ($st->fetch()) return ['ok'=>false,'error'=>'An account with this email already exists.'];
    $count = (int)$db->query("SELECT COUNT(*) FROM users")->fetchColumn();
    $role = $count === 0 ? 'admin' : 'user'; // first account = admin (documented)
    $db->prepare("INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,?)")
       ->execute([trim($name),$email,password_hash($password,PASSWORD_DEFAULT),$role]);
    $id = (int)$db->lastInsertId();
    audit($db,$id,'register',$email);
    return ['ok'=>true,'id'=>$id,'role'=>$role];
}

function is_suppressed(PDO $db, int $userId, string $email): bool {
    $st = $db->prepare("SELECT id FROM suppressions WHERE user_id=? AND email=?");
    $st->execute([$userId,$email]); return (bool)$st->fetch();
}

function suppress(PDO $db, int $userId, string $email, string $reason): void {
    $email = normalize_email($email); if (!$email) return;
    $st = $db->prepare("SELECT id FROM suppressions WHERE user_id=? AND email=?"); $st->execute([$userId,$email]);
    if (!$st->fetch()) $db->prepare("INSERT INTO suppressions(user_id,email,reason) VALUES(?,?,?)")->execute([$userId,$email,$reason]);
}

/**
 * Add/import a subscriber. $confirmed=true only when documented consent exists.
 * Suppressed addresses are never (re)subscribed.
 * Returns ['ok'=>bool,'status'=>..., 'id'=>?, 'token'=>?, 'error'=>?]
 */
function add_subscriber(PDO $db, int $userId, string $email, string $name, string $source, bool $confirmed, ?int $listId = null): array {
    $email = normalize_email($email);
    if (!$email) return ['ok'=>false,'error'=>'invalid_email'];
    if (is_suppressed($db,$userId,$email)) return ['ok'=>false,'error'=>'suppressed','status'=>'suppressed'];
    $st = $db->prepare("SELECT * FROM subscribers WHERE user_id=? AND email=?"); $st->execute([$userId,$email]);
    $existing = $st->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        if (in_array($existing['status'], ['unsubscribed','bounced','complained'], true)) {
            return ['ok'=>false,'error'=>'previously_'.$existing['status'],'status'=>$existing['status'],'id'=>(int)$existing['id']];
        }
        $id = (int)$existing['id']; $token = $existing['token']; $status = $existing['status'];
        if ($confirmed && $status === 'pending') {
            $db->prepare("UPDATE subscribers SET status='subscribed',consent_at=CURRENT_TIMESTAMP,consent_source=? WHERE id=?")->execute([$source,$id]);
            $db->prepare("INSERT INTO consent_events(subscriber_id,event,source) VALUES(?,?,?)")->execute([$id,'confirmed',$source]);
            $status = 'subscribed';
        }
    } else {
        // plan quota (sample limits)
        $st2 = $db->prepare("SELECT plan FROM users WHERE id=?"); $st2->execute([$userId]);
        $plan = plans()[$st2->fetchColumn() ?: 'free'] ?? plans()['free'];
        $st3 = $db->prepare("SELECT COUNT(*) FROM subscribers WHERE user_id=?"); $st3->execute([$userId]);
        if ((int)$st3->fetchColumn() >= $plan['subscribers']) return ['ok'=>false,'error'=>'quota_exceeded'];
        $status = $confirmed ? 'subscribed' : 'pending';
        $token = bin2hex(random_bytes(24));
        $db->prepare("INSERT INTO subscribers(user_id,email,name,status,consent_source,consent_at,token) VALUES(?,?,?,?,?,?,?)")
           ->execute([$userId,$email,trim($name),$status,$source,$confirmed?date('Y-m-d H:i:s'):null,$token]);
        $id = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO consent_events(subscriber_id,event,source) VALUES(?,?,?)")
           ->execute([$id,$confirmed?'confirmed':'pending_optin',$source]);
    }
    if ($listId) {
        $st = $db->prepare("SELECT id FROM lists WHERE id=? AND user_id=?"); $st->execute([$listId,$userId]);
        if ($st->fetch()) {
            $chk = $db->prepare("SELECT 1 FROM list_members WHERE list_id=? AND subscriber_id=?"); $chk->execute([$listId,$id]);
            if (!$chk->fetch()) $db->prepare("INSERT INTO list_members(list_id,subscriber_id) VALUES(?,?)")->execute([$listId,$id]);
        }
    }
    return ['ok'=>true,'id'=>$id,'status'=>$status,'token'=>$token];
}

function confirm_by_token(PDO $db, string $token): array {
    $st = $db->prepare("SELECT * FROM subscribers WHERE token=?"); $st->execute([$token]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if (!$s) return ['ok'=>false,'error'=>'Invalid confirmation link.'];
    if (is_suppressed($db,(int)$s['user_id'],$s['email'])) return ['ok'=>false,'error'=>'This address is suppressed and cannot be subscribed.'];
    if ($s['status'] === 'subscribed') return ['ok'=>true,'already'=>true,'email'=>$s['email']];
    if ($s['status'] !== 'pending') return ['ok'=>false,'error'=>'This address cannot be confirmed (status: '.$s['status'].').'];
    $db->prepare("UPDATE subscribers SET status='subscribed',consent_at=CURRENT_TIMESTAMP WHERE id=?")->execute([$s['id']]);
    $db->prepare("INSERT INTO consent_events(subscriber_id,event,source) VALUES(?,?,?)")->execute([$s['id'],'confirmed','double_optin_link']);
    return ['ok'=>true,'email'=>$s['email']];
}

function unsubscribe_by_token(PDO $db, string $token): array {
    $st = $db->prepare("SELECT * FROM subscribers WHERE token=?"); $st->execute([$token]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if (!$s) return ['ok'=>false,'error'=>'Invalid unsubscribe link.'];
    if ($s['status'] !== 'unsubscribed') {
        $db->prepare("UPDATE subscribers SET status='unsubscribed' WHERE id=?")->execute([$s['id']]);
        $db->prepare("INSERT INTO consent_events(subscriber_id,event,source) VALUES(?,?,?)")->execute([$s['id'],'unsubscribed','one_click_link']);
        suppress($db,(int)$s['user_id'],$s['email'],'unsubscribed');
        // cancel any queued recipients for this subscriber
        $db->prepare("UPDATE recipients SET status='unsubscribed' WHERE subscriber_id=? AND status='queued'")->execute([$s['id']]);
    }
    return ['ok'=>true,'email'=>$s['email']];
}

/**
 * Queue a campaign: creates recipient rows ONLY for subscribed, non-suppressed
 * list members. Idempotent — re-queuing never duplicates recipients.
 */
function queue_campaign(PDO $db, int $campaignId, int $userId): array {
    $st = $db->prepare("SELECT * FROM email_campaigns WHERE id=? AND user_id=?"); $st->execute([$campaignId,$userId]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) return ['ok'=>false,'error'=>'Campaign not found.'];
    if (in_array($c['status'], ['sent','sending'], true)) return ['ok'=>false,'error'=>'Campaign already sent/sending; duplicate send prevented.'];
    if (!$c['list_id']) return ['ok'=>false,'error'=>'Choose a subscriber list first.'];

    $st = $db->prepare("SELECT s.id,s.email FROM subscribers s JOIN list_members m ON m.subscriber_id=s.id
        WHERE m.list_id=? AND s.user_id=? AND s.status='subscribed'
        AND NOT EXISTS (SELECT 1 FROM suppressions x WHERE x.user_id=s.user_id AND x.email=s.email)");
    $st->execute([$c['list_id'],$userId]);
    $members = $st->fetchAll(PDO::FETCH_ASSOC);

    // monthly send quota (sample plan limits)
    $st2 = $db->prepare("SELECT plan FROM users WHERE id=?"); $st2->execute([$userId]);
    $plan = plans()[$st2->fetchColumn() ?: 'free'] ?? plans()['free'];
    $monthStart = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? "DATE_FORMAT(NOW(),'%Y-%m-01')" : "date('now','start of month')";
    $st3 = $db->prepare("SELECT COUNT(*) FROM recipients r JOIN email_campaigns c ON c.id=r.campaign_id
        WHERE c.user_id=? AND r.queued_at >= $monthStart");
    $st3->execute([$userId]); $used = (int)$st3->fetchColumn();
    $existing = $db->prepare("SELECT COUNT(*) FROM recipients WHERE campaign_id=?"); $existing->execute([$campaignId]);
    $already = (int)$existing->fetchColumn();
    if ($used - $already + count($members) > $plan['sends_month'])
        return ['ok'=>false,'error'=>'Monthly send quota (sample plan) would be exceeded. Upgrade plan or reduce audience.'];

    $added = 0;
    $ins = $db->prepare("INSERT INTO recipients(campaign_id,subscriber_id,email) VALUES(?,?,?)");
    $chk = $db->prepare("SELECT id FROM recipients WHERE campaign_id=? AND subscriber_id=?");
    foreach ($members as $m) {
        $chk->execute([$campaignId,$m['id']]);
        if ($chk->fetch()) continue; // duplicate-send prevention
        $ins->execute([$campaignId,$m['id'],$m['email']]); $added++;
    }
    $db->prepare("UPDATE email_campaigns SET status='queued' WHERE id=?")->execute([$campaignId]);
    audit($db,$userId,'campaign_queued',"campaign $campaignId recipients +$added");
    return ['ok'=>true,'added'=>$added,'audience'=>count($members)];
}

/**
 * Attempt to hand queued recipients to the mail transport.
 * If no provider is configured ($mailEnabled=false) NOTHING is sent and the
 * campaign is marked blocked_no_provider — never a fake success.
 * $sender is injectable for tests; default uses PHP mail().
 */
function process_campaign(PDO $db, int $campaignId, int $userId, bool $mailEnabled, string $baseUrl = '', ?callable $sender = null, int $limit = 500): array {
    $st = $db->prepare("SELECT * FROM email_campaigns WHERE id=? AND user_id=?"); $st->execute([$campaignId,$userId]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) return ['ok'=>false,'error'=>'Campaign not found.'];
    if ($c['status'] === 'draft' || $c['status'] === 'scheduled') {
        $q = queue_campaign($db,$campaignId,$userId);
        if (!$q['ok']) return $q;
        $st->execute([$campaignId,$userId]); $c = $st->fetch(PDO::FETCH_ASSOC);
    }
    if (!$mailEnabled) {
        $db->prepare("UPDATE email_campaigns SET status='blocked_no_provider' WHERE id=?")->execute([$campaignId]);
        return ['ok'=>false,'blocked'=>true,'error'=>'No email provider/SMTP is connected. Recipients stay queued; nothing was sent. Configure mail in config.php (see README).'];
    }
    $sender ??= function (string $to, string $subject, string $html, string $fromName, string $fromEmail, string $unsubUrl): bool {
        $headers = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\n";
        $headers .= 'From: ' . preg_replace('/[\r\n]/','',$fromName) . ' <' . $fromEmail . ">\r\n";
        if ($unsubUrl) $headers .= "List-Unsubscribe: <$unsubUrl>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n";
        return mail($to, $subject, $html, $headers);
    };
    $db->prepare("UPDATE email_campaigns SET status='sending' WHERE id=?")->execute([$campaignId]);
    $st = $db->prepare("SELECT r.*, s.token, s.status AS sub_status FROM recipients r JOIN subscribers s ON s.id=r.subscriber_id
        WHERE r.campaign_id=? AND r.status='queued' LIMIT " . (int)$limit);
    $st->execute([$campaignId]);
    $sent = 0; $failed = 0; $skipped = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        // Re-check suppression/status at send time — never send to suppressed.
        if ($r['sub_status'] !== 'subscribed' || is_suppressed($db,$userId,$r['email'])) {
            $db->prepare("UPDATE recipients SET status='suppressed' WHERE id=?")->execute([$r['id']]); $skipped++; continue;
        }
        $unsub = rtrim($baseUrl,'/') . '/?r=unsubscribe&token=' . $r['token'];
        $html = sanitize_html($c['html_body']) . '<hr><p style="font-size:12px;color:#666">You received this because you subscribed. <a href="'.htmlspecialchars($unsub,ENT_QUOTES,'UTF-8').'">Unsubscribe</a></p>';
        $ok = false;
        try { $ok = (bool)$sender($r['email'],$c['subject'],$html,$c['from_name'] ?: 'Mailer',$c['from_email'],$unsub); }
        catch (Throwable $e) { $ok = false; }
        if ($ok) {
            $db->prepare("UPDATE recipients SET status='sent',sent_at=CURRENT_TIMESTAMP WHERE id=?")->execute([$r['id']]);
            $db->prepare("INSERT INTO delivery_events(campaign_id,recipient_id,email,event,detail) VALUES(?,?,?,?,?)")
               ->execute([$campaignId,$r['id'],$r['email'],'handed_to_transport','Accepted by local mail transport; delivery not yet confirmed']);
            $sent++;
        } else {
            $db->prepare("UPDATE recipients SET status='failed',error='mail transport rejected' WHERE id=?")->execute([$r['id']]);
            $db->prepare("INSERT INTO delivery_events(campaign_id,recipient_id,email,event) VALUES(?,?,?,?)")
               ->execute([$campaignId,$r['id'],$r['email'],'failed']);
            $failed++;
        }
    }
    $left = $db->prepare("SELECT COUNT(*) FROM recipients WHERE campaign_id=? AND status='queued'"); $left->execute([$campaignId]);
    $status = (int)$left->fetchColumn() > 0 ? 'queued' : 'sent';
    $db->prepare("UPDATE email_campaigns SET status=?,sent_at=CASE WHEN ?='sent' THEN CURRENT_TIMESTAMP ELSE sent_at END WHERE id=?")
       ->execute([$status,$status,$campaignId]);
    audit($db,$userId,'campaign_processed',"campaign $campaignId sent=$sent failed=$failed skipped=$skipped");
    return ['ok'=>true,'sent'=>$sent,'failed'=>$failed,'skipped_suppressed'=>$skipped,'status'=>$status];
}

/** Provider webhook event (bounce/complaint/delivered/open/click). Idempotent by event_id. */
function handle_webhook_event(PDO $db, string $eventId, string $type, string $email, ?int $campaignId = null): array {
    $email = normalize_email($email);
    if (!$email || $eventId === '') return ['ok'=>false,'error'=>'Missing event_id or valid email.'];
    $st = $db->prepare("SELECT id FROM webhook_events WHERE event_id=?"); $st->execute([$eventId]);
    if ($st->fetch()) return ['ok'=>true,'duplicate'=>true];
    $db->prepare("INSERT INTO webhook_events(event_id,payload) VALUES(?,?)")->execute([$eventId,json_encode(['type'=>$type,'email'=>$email,'campaign_id'=>$campaignId])]);

    $st = $db->prepare("SELECT * FROM subscribers WHERE email=?"); $st->execute([$email]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $uid = (int)$s['user_id'];
        if ($type === 'bounce' || $type === 'hard_bounce') {
            $db->prepare("UPDATE subscribers SET status='bounced' WHERE id=?")->execute([$s['id']]);
            suppress($db,$uid,$email,'hard_bounce');
        } elseif ($type === 'complaint' || $type === 'spam') {
            $db->prepare("UPDATE subscribers SET status='complained' WHERE id=?")->execute([$s['id']]);
            suppress($db,$uid,$email,'spam_complaint');
        } elseif ($type === 'unsubscribe') {
            unsubscribe_by_token($db,$s['token']);
        }
        if ($campaignId) {
            $map = ['delivered'=>'delivered','bounce'=>'bounced','hard_bounce'=>'bounced','complaint'=>'complained','open'=>'opened','click'=>'clicked'];
            if (isset($map[$type])) {
                $db->prepare("UPDATE recipients SET status=? WHERE campaign_id=? AND subscriber_id=? AND status NOT IN ('unsubscribed','suppressed')")
                   ->execute([$map[$type],$campaignId,$s['id']]);
            }
        }
        $db->prepare("INSERT INTO delivery_events(campaign_id,email,event) VALUES(?,?,?)")->execute([$campaignId,$email,$type]);
    }
    return ['ok'=>true,'duplicate'=>false];
}

function segment_count(PDO $db, int $userId, ?int $listId, string $status, string $term): int {
    $sql = "SELECT COUNT(*) FROM subscribers s WHERE s.user_id=? AND s.status=?";
    $args = [$userId,$status];
    if ($listId) { $sql .= " AND EXISTS (SELECT 1 FROM list_members m WHERE m.list_id=? AND m.subscriber_id=s.id)"; $args[] = $listId; }
    if ($term !== '') { $sql .= " AND (s.email LIKE ? OR s.name LIKE ?)"; $args[] = "%$term%"; $args[] = "%$term%"; }
    $st = $db->prepare($sql); $st->execute($args);
    return (int)$st->fetchColumn();
}
