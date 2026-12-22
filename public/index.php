<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
$route = $_GET['r'] ?? 'home';
$db = db();
$app = $CONFIG['app_name'];

function layout(string $title, string $body, ?array $user = null): void {
    global $app, $DEMO_MODE, $CONFIG;
    $flash = '';
    foreach ($_SESSION['flash'] ?? [] as [$t,$m]) $flash .= '<div class="alert '.e($t).'">'.e($m).'</div>';
    $_SESSION['flash'] = [];
    if ($user) {
        $nav = '<a href="?r=dashboard">Dashboard</a><a href="?r=lists">Lists</a><a href="?r=subscribers">Subscribers</a>'
             . '<a href="?r=segments">Segments</a><a href="?r=templates">Templates</a><a href="?r=campaigns">Campaigns</a>'
             . '<a href="?r=suppressions">Suppressions</a><a href="?r=reports">Reports</a><a href="?r=settings">Settings</a>'
             . ($user['role']==='admin' ? '<a href="?r=admin">Admin</a>' : '')
             . '<form method="post" action="?r=logout" class="inline">'.csrf_field().'<button class="linkbtn">Logout ('.e($user['name']).')</button></form>';
    } else {
        $nav = '<a href="?r=home">Home</a><a href="?r=pricing">Pricing</a><a href="?r=faq">FAQ</a><a href="?r=login">Login</a><a class="btn small" href="?r=register">Start free</a>';
    }
    $demo = $DEMO_MODE ? '<div class="demobar">Demo mode (SQLite, no config.php) — email sending is <strong>not connected</strong>; campaigns queue but nothing is sent. See README for MySQL + SMTP setup.</div>' : '';
    $mailNote = (!$DEMO_MODE && empty($CONFIG['mail_enabled'])) ? '<div class="demobar">Email provider/SMTP is <strong>not connected</strong> (mail_enabled=false). Campaigns can be built and queued, but nothing will be sent.</div>' : '';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>'.e($title).' · '.e($app).'</title><meta name="description" content="Permission-based email marketing: lists, consent, templates, campaigns, suppressions and reporting.">'
       . '<link rel="stylesheet" href="assets/style.css"></head><body>'
       . '<header><a class="logo" href="?r=home">✉ '.e($app).'</a><nav>'.$nav.'</nav></header>'
       . $demo . $mailNote
       . '<main>'.$flash.$body.'</main>'
       . '<footer><a href="?r=privacy">Privacy</a> · <a href="?r=terms">Terms</a> · Permission-based email only — no purchased lists.</footer>'
       . '<script src="assets/app.js" defer></script></body></html>';
}
function pagination(int $page, int $total, int $per, string $route, array $params=[]): string {
    $pages = max(1,(int)ceil($total/$per)); if ($pages<2) return '';
    $h='<div class="pager">';
    for($i=1;$i<=$pages;$i++){ $q=http_build_query(array_merge(['r'=>$route,'page'=>$i],$params));
        $h.='<a class="'.($i===$page?'cur':'').'" href="?'.$q.'">'.$i.'</a>'; }
    return $h.'</div>';
}
function own_row(PDO $db,string $table,int $id,int $uid): ?array {
    $st=$db->prepare("SELECT * FROM $table WHERE id=? AND user_id=?"); $st->execute([$id,$uid]);
    return $st->fetch() ?: null;
}

/* ---------- Webhook (provider bounce/complaint/delivery) ---------- */
if ($route === 'webhook') {
    header('Content-Type: application/json');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error'=>'POST only']); exit; }
    $secret = $CONFIG['webhook_secret'] ?? '';
    if ($secret === '') { http_response_code(503); echo json_encode(['error'=>'Webhook not configured: set webhook_secret in config.php']); exit; }
    $given = $_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? '';
    if (!hash_equals($secret,$given)) { http_response_code(401); echo json_encode(['error'=>'Bad webhook secret']); exit; }
    $data = json_decode(file_get_contents('php://input') ?: '', true) ?: $_POST;
    $res = handle_webhook_event($db,(string)($data['event_id']??''),(string)($data['type']??''),(string)($data['email']??''),
        isset($data['campaign_id'])?(int)$data['campaign_id']:null);
    echo json_encode($res); exit;
}

/* ---------- One-click unsubscribe / confirm (public, token) ---------- */
if ($route === 'unsubscribe') {
    $token = $_GET['token'] ?? ($_POST['token'] ?? '');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') { // includes List-Unsubscribe-Post one-click
        $res = unsubscribe_by_token($db,$token);
        layout('Unsubscribe', $res['ok']
            ? '<h1>Unsubscribed</h1><p>'.e($res['email']).' will no longer receive campaigns from this sender.</p>'
            : '<h1>Unsubscribe</h1><div class="alert err">'.e($res['error']).'</div>');
        exit;
    }
    layout('Unsubscribe','<h1>Unsubscribe?</h1><p>Confirm to stop receiving these emails.</p>'
        .'<form method="post"><input type="hidden" name="token" value="'.e($token).'"><button class="btn">Yes, unsubscribe me</button></form>');
    exit;
}
if ($route === 'confirm') {
    $res = confirm_by_token($db,$_GET['token'] ?? '');
    layout('Confirm subscription', $res['ok']
        ? '<h1>Subscription confirmed</h1><p>'.e($res['email']).' is now subscribed. Thank you!</p>'
        : '<h1>Confirm subscription</h1><div class="alert err">'.e($res['error']).'</div>');
    exit;
}

/* ---------- Public pages ---------- */
if ($route === 'home') {
    $cards='';
    foreach ([['Lists & segments','Organize consenting subscribers into lists and saved segments.'],
              ['Confirmed consent','Double opt-in links and a full consent-event log per subscriber.'],
              ['Templates & campaigns','Sanitized HTML templates, scheduling, test sends and duplicate-send protection.'],
              ['Suppressions','Unsubscribes, bounces and complaints are suppressed automatically — never emailed again.'],
              ['Delivery webhooks','Provider bounce/complaint/delivery events update per-message states.'],
              ['Reporting','Per-campaign queued/sent/bounced/unsubscribed counts from real data.']] as [$t,$d])
        $cards.='<div class="card"><h3>'.e($t).'</h3><p>'.e($d).'</p></div>';
    layout('Email marketing for small businesses',
        '<section class="hero"><h1>Permission-based email campaigns, done properly.</h1>'
        .'<p>Import consenting subscribers, test a campaign, schedule sending, and handle bounces &amp; unsubscribes automatically.</p>'
        .'<p><a class="btn" href="?r=register">Create free account</a> <a class="btn ghost" href="?r=pricing">See pricing</a></p>'
        .'<p class="muted">Sending requires your own verified SMTP/provider — this app never fakes delivery.</p></section>'
        .'<section class="grid">'.$cards.'</section>');
    exit;
}
if ($route === 'pricing') {
    $h='<h1>Pricing</h1><p class="muted">Sample pricing — the owner must set real prices and connect a payment gateway before charging anyone. No payment gateway is connected in this build.</p><div class="grid">';
    foreach (plans() as $p) $h.='<div class="card"><h3>'.e($p['name']).'</h3><p class="price">₹'.number_format($p['price']).'/mo</p><ul><li>'.number_format($p['subscribers']).' subscribers</li><li>'.number_format($p['sends_month']).' sends/month</li><li>Lists, segments, templates</li><li>Suppression &amp; reporting</li></ul><a class="btn" href="?r=register">Start</a></div>';
    layout('Pricing',$h.'</div>'); exit;
}
if ($route === 'faq') {
    layout('FAQ','<h1>FAQ</h1>'
      .'<h3>Can I import a purchased list?</h3><p>No. Only import people who gave you permission; you must attest consent and record its source.</p>'
      .'<h3>Does it send email out of the box?</h3><p>No. Connect your own SMTP/provider and verified sending domain (SPF/DKIM/DMARC). Until then campaigns queue and are clearly marked blocked — nothing is faked.</p>'
      .'<h3>How do unsubscribes work?</h3><p>Every campaign includes a one-click unsubscribe link; unsubscribed addresses are suppressed and canceled from queues.</p>');
    exit;
}
if ($route === 'privacy' || $route === 'terms') {
    layout(ucfirst($route),'<h1>'.ucfirst($route).'</h1><div class="alert err">Placeholder — owner must replace with reviewed legal text before launch.</div>'
      .'<p>'.($route==='privacy'
        ? 'We store account details, subscriber emails/names, consent records and campaign delivery events solely to operate the service. Subscribers can unsubscribe at any time; account holders can export and delete their data from Settings.'
        : 'Use only for permission-based email. No spam, no purchased lists, no misleading headers. You are responsible for your sending domain authentication and legal compliance.').'</p>');
    exit;
}
if ($route === 'install') {
    $users = 0; $err='';
    try { $users=(int)$db->query("SELECT COUNT(*) FROM users")->fetchColumn(); }
    catch (Throwable $ex) {
        if ($CONFIG['db_driver']==='mysql') {
            try { $sql=file_get_contents(dirname(__DIR__).'/database/schema.sql');
                  foreach (array_filter(array_map('trim',explode(";\n",$sql))) as $s) if($s!=='') $db->exec($s);
                  $users=0;
            } catch (Throwable $e2) { $err=$e2->getMessage(); }
        } else $err=$ex->getMessage();
    }
    $checks='<ul><li>PHP '.e(PHP_VERSION).' '.(version_compare(PHP_VERSION,'8.1','>=')?'✓':'✗ (need 8.1+, target 8.3)').'</li>'
      .'<li>PDO MySQL: '.(extension_loaded('pdo_mysql')?'✓':'not loaded').' · PDO SQLite: '.(extension_loaded('pdo_sqlite')?'✓':'not loaded').'</li>'
      .'<li>Mode: '.($DEMO_MODE?'Demo SQLite (no config.php)':'config.php present, driver='.e($CONFIG['db_driver'])).'</li>'
      .'<li>Mail provider: '.(!empty($CONFIG['mail_enabled'])?'enabled in config':'NOT connected').'</li>'
      .'<li>Accounts: '.$users.'</li></ul>';
    layout('Install','<h1>Install / status</h1>'.$checks.($err?'<div class="alert err">'.e($err).'</div>':'')
      .($users===0?'<p>No accounts yet — <a href="?r=register">register</a>; the first account becomes admin.</p>'
                  :'<p>Installed. Delete/lock access to this page in production if desired.</p>'));
    exit;
}

/* ---------- Auth ---------- */
if ($route === 'register') {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        csrf_check();
        $res = create_user($db,$_POST['name']??'',$_POST['email']??'',$_POST['password']??'');
        if ($res['ok']) { session_regenerate_id(true); $_SESSION['uid']=$res['id'];
            flash('Welcome!'.($res['role']==='admin'?' You are the first user, so you have admin access.':''));
            redirect('dashboard'); }
        flash($res['error'],'err'); redirect('register');
    }
    layout('Register','<h1>Create account</h1><form method="post" class="form">'.csrf_field()
      .'<label>Name<input name="name" required></label><label>Email<input type="email" name="email" required></label>'
      .'<label>Password (8+ chars)<input type="password" name="password" required minlength="8"></label>'
      .'<button class="btn">Register</button><p>Already have an account? <a href="?r=login">Login</a></p></form>');
    exit;
}
if ($route === 'login') {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        csrf_check();
        $_SESSION['login_tries'] = ($_SESSION['login_tries']??0)+1;
        if ($_SESSION['login_tries']>10) { flash('Too many attempts. Wait and retry.','err'); redirect('login'); }
        $st=$db->prepare("SELECT * FROM users WHERE email=?"); $st->execute([normalize_email($_POST['email']??'')??'']);
        $u=$st->fetch();
        if ($u && password_verify($_POST['password']??'',$u['password_hash'])) {
            session_regenerate_id(true); $_SESSION['uid']=(int)$u['id']; $_SESSION['login_tries']=0;
            redirect('dashboard');
        }
        flash('Invalid email or password.','err'); redirect('login');
    }
    layout('Login','<h1>Login</h1><form method="post" class="form">'.csrf_field()
      .'<label>Email<input type="email" name="email" required></label><label>Password<input type="password" name="password" required></label>'
      .'<button class="btn">Login</button><p>New here? <a href="?r=register">Register</a></p></form>');
    exit;
}
if ($route === 'logout' && $_SERVER['REQUEST_METHOD']==='POST') {
    csrf_check(); session_destroy(); header('Location: ?r=home'); exit;
}

/* ---------- Everything below needs login ---------- */
$user = require_login(); $uid = (int)$user['id'];

if ($route === 'dashboard') {
    $q=function($sql) use($db,$uid){$st=$db->prepare($sql);$st->execute([$uid]);return (int)$st->fetchColumn();};
    $stats=[['Subscribers (subscribed)',$q("SELECT COUNT(*) FROM subscribers WHERE user_id=? AND status='subscribed'")],
            ['Pending opt-in',$q("SELECT COUNT(*) FROM subscribers WHERE user_id=? AND status='pending'")],
            ['Lists',$q("SELECT COUNT(*) FROM lists WHERE user_id=?")],
            ['Campaigns',$q("SELECT COUNT(*) FROM email_campaigns WHERE user_id=?")],
            ['Suppressed',$q("SELECT COUNT(*) FROM suppressions WHERE user_id=?")],
            ['Recipients sent',$q("SELECT COUNT(*) FROM recipients r JOIN email_campaigns c ON c.id=r.campaign_id WHERE c.user_id=? AND r.status IN ('sent','delivered','opened','clicked')")]];
    $h='<h1>Dashboard</h1><div class="grid">';
    foreach($stats as [$t,$v]) $h.='<div class="card stat"><span>'.$v.'</span><p>'.e($t).'</p></div>';
    $h.='</div><h2>Quick start</h2><ol><li><a href="?r=lists">Create a list</a></li><li><a href="?r=subscribers">Add/import consenting subscribers</a></li>'
       .'<li><a href="?r=templates">Make a template</a></li><li><a href="?r=campaigns">Build &amp; schedule a campaign</a></li></ol>'
       .'<p class="muted">Plan: '.e(plans()[$user['plan']]['name']??$user['plan']).' · Mail provider: '.(!empty($CONFIG['mail_enabled'])?'enabled':'<strong>not connected</strong>').'</p>';
    layout('Dashboard',$h,$user); exit;
}

/* ---------- Lists ---------- */
if ($route === 'lists') {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        csrf_check(); $act=$_POST['action']??'create';
        if ($act==='create') {
            $name=trim($_POST['name']??''); if($name===''){flash('List name required.','err');redirect('lists');}
            $db->prepare("INSERT INTO lists(user_id,name,description) VALUES(?,?,?)")->execute([$uid,$name,trim($_POST['description']??'')]);
            flash('List created.');
        } elseif ($act==='delete') {
            $id=(int)$_POST['id'];
            if (own_row($db,'lists',$id,$uid)) { $db->prepare("DELETE FROM list_members WHERE list_id=?")->execute([$id]);
                $db->prepare("DELETE FROM lists WHERE id=? AND user_id=?")->execute([$id,$uid]); flash('List deleted (subscribers kept).'); }
        }
        redirect('lists');
    }
    $st=$db->prepare("SELECT l.*,COUNT(m.subscriber_id) members FROM lists l LEFT JOIN list_members m ON m.list_id=l.id WHERE l.user_id=? GROUP BY l.id ORDER BY l.id DESC");
    $st->execute([$uid]); $rows='';
    foreach($st as $l) $rows.='<tr><td>'.e($l['name']).'</td><td>'.e($l['description']).'</td><td>'.$l['members'].'</td><td>'.e($l['created_at']).'</td>'
      .'<td><a href="?r=subscribers&list_id='.$l['id'].'">Members</a> <form method="post" class="inline" onsubmit="return confirm(\'Delete list?\')">'.csrf_field()
      .'<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="'.$l['id'].'"><button class="linkbtn danger">Delete</button></form></td></tr>';
    layout('Lists','<h1>Subscriber lists</h1><form method="post" class="form inline-form">'.csrf_field()
      .'<label>Name<input name="name" required></label><label>Description<input name="description"></label><button class="btn">Create list</button></form>'
      .'<div class="tablewrap"><table><tr><th>Name</th><th>Description</th><th>Members</th><th>Created</th><th></th></tr>'
      .($rows?:'<tr><td colspan="5">No lists yet.</td></tr>').'</table></div>',$user); exit;
}

/* ---------- Subscribers ---------- */
if ($route === 'subscribers') {
    $lists=$db->prepare("SELECT * FROM lists WHERE user_id=? ORDER BY name"); $lists->execute([$uid]); $lists=$lists->fetchAll();
    $listOpts='<option value="">— no list —</option>';
    foreach($lists as $l) $listOpts.='<option value="'.$l['id'].'">'.e($l['name']).'</option>';

    if ($_SERVER['REQUEST_METHOD']==='POST') {
        csrf_check(); $act=$_POST['action']??'add';
        if ($act==='add' || $act==='import') {
            if (empty($_POST['consent_attest']) && $act==='import') { flash('You must attest these people gave permission. Import canceled.','err'); redirect('subscribers'); }
            $source=trim($_POST['consent_source']??'manual'); $listId=(int)($_POST['list_id']??0)?:null;
            $confirmed=!empty($_POST['consent_attest']);
            if ($act==='add') {
                $res=add_subscriber($db,$uid,$_POST['email']??'',$_POST['name']??'',$source,$confirmed,$listId);
                if ($res['ok']) {
                    if ($res['status']==='pending') flash('Added as pending. Send them this confirmation link (email not connected, copy it yourself): '.base_url().'/?r=confirm&token='.$res['token']);
                    else flash('Subscriber added ('.$res['status'].').');
                } else flash('Not added: '.$res['error'],'err');
            } else {
                $text=$_POST['csv']??'';
                if (!empty($_FILES['csv_file']['tmp_name']) && $_FILES['csv_file']['size']<1048576)
                    $text=file_get_contents($_FILES['csv_file']['tmp_name']);
                $added=0;$skipped=0;$details=[];
                foreach (preg_split('/\r\n|\r|\n/',trim($text)) as $line) {
                    if(trim($line)==='')continue;
                    $parts=str_getcsv($line); $email=trim($parts[0]??''); $name=trim($parts[1]??'');
                    if (strtolower($email)==='email') continue; // header
                    $res=add_subscriber($db,$uid,$email,$name,$source,$confirmed,$listId);
                    if($res['ok'])$added++; else {$skipped++; $details[]=$email.': '.$res['error'];}
                }
                flash("Import done: $added added/updated, $skipped skipped.".($details?' '.implode('; ',array_slice($details,0,10)):''));
            }
        } elseif ($act==='unsubscribe' || $act==='suppress' || $act==='delete') {
            $s=own_row($db,'subscribers',(int)$_POST['id'],$uid);
            if ($s) {
                if($act==='unsubscribe') unsubscribe_by_token($db,$s['token']);
                if($act==='suppress'){ suppress($db,$uid,$s['email'],'manual'); $db->prepare("UPDATE subscribers SET status='unsubscribed' WHERE id=?")->execute([$s['id']]); }
                if($act==='delete'){ $db->prepare("DELETE FROM list_members WHERE subscriber_id=?")->execute([$s['id']]);
                    $db->prepare("DELETE FROM subscribers WHERE id=? AND user_id=?")->execute([$s['id'],$uid]); }
                flash('Done.');
            }
        }
        redirect('subscribers');
    }
    if (($_GET['export']??'')==='csv') {
        header('Content-Type: text/csv'); header('Content-Disposition: attachment; filename="subscribers.csv"');
        $out=fopen('php://output','w'); fputcsv($out,['email','name','status','consent_source','consent_at','created_at']);
        $st=$db->prepare("SELECT email,name,status,consent_source,consent_at,created_at FROM subscribers WHERE user_id=? ORDER BY id");
        $st->execute([$uid]); foreach($st as $r) fputcsv($out,$r); exit;
    }
    $search=trim($_GET['q']??''); $status=$_GET['status']??''; $listId=(int)($_GET['list_id']??0);
    $page=max(1,(int)($_GET['page']??1)); $per=20;
    $where="s.user_id=?"; $args=[$uid];
    if($search!==''){$where.=" AND (s.email LIKE ? OR s.name LIKE ?)";$args[]="%$search%";$args[]="%$search%";}
    if(in_array($status,['subscribed','pending','unsubscribed','bounced','complained'],true)){$where.=" AND s.status=?";$args[]=$status;}
    if($listId){$where.=" AND EXISTS(SELECT 1 FROM list_members m WHERE m.list_id=? AND m.subscriber_id=s.id)";$args[]=$listId;}
    $st=$db->prepare("SELECT COUNT(*) FROM subscribers s WHERE $where");$st->execute($args);$total=(int)$st->fetchColumn();
    $st=$db->prepare("SELECT s.* FROM subscribers s WHERE $where ORDER BY s.id DESC LIMIT $per OFFSET ".(($page-1)*$per));
    $st->execute($args); $rows='';
    foreach($st as $s) $rows.='<tr><td>'.e($s['email']).'</td><td>'.e($s['name']).'</td><td><span class="badge">'.e($s['status']).'</span></td>'
      .'<td>'.e($s['consent_source']).'<br><small>'.e($s['consent_at']??'—').'</small></td>'
      .'<td><a href="?r=consent&id='.$s['id'].'">Consent log</a> '
      .'<form method="post" class="inline">'.csrf_field().'<input type="hidden" name="action" value="unsubscribe"><input type="hidden" name="id" value="'.$s['id'].'"><button class="linkbtn">Unsubscribe</button></form> '
      .'<form method="post" class="inline" onsubmit="return confirm(\'Delete subscriber?\')">'.csrf_field().'<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="'.$s['id'].'"><button class="linkbtn danger">Delete</button></form></td></tr>';
    $statusOpts='<option value="">All statuses</option>';
    foreach(['subscribed','pending','unsubscribed','bounced','complained'] as $s2)
        $statusOpts.='<option '.($status===$s2?'selected':'').' value="'.$s2.'">'.$s2.'</option>';
    layout('Subscribers','<h1>Subscribers ('.$total.')</h1>'
      .'<form method="get" class="inline-form"><input type="hidden" name="r" value="subscribers"><input name="q" placeholder="Search email/name" value="'.e($search).'">'
      .'<select name="status">'.$statusOpts.'</select><button class="btn ghost">Filter</button> <a href="?r=subscribers&export=csv">Export CSV</a></form>'
      .'<div class="tablewrap"><table><tr><th>Email</th><th>Name</th><th>Status</th><th>Consent</th><th>Actions</th></tr>'
      .($rows?:'<tr><td colspan="5">No subscribers match.</td></tr>').'</table></div>'
      .pagination($page,$total,$per,'subscribers',['q'=>$search,'status'=>$status,'list_id'=>$listId])
      .'<h2>Add one</h2><form method="post" class="form">'.csrf_field().'<input type="hidden" name="action" value="add">'
      .'<label>Email<input type="email" name="email" required></label><label>Name<input name="name"></label>'
      .'<label>List<select name="list_id">'.$listOpts.'</select></label><label>Consent source<input name="consent_source" placeholder="e.g. website signup form" required></label>'
      .'<label class="check"><input type="checkbox" name="consent_attest" value="1"> This person gave documented permission (unchecked = pending double opt-in)</label>'
      .'<button class="btn">Add subscriber</button></form>'
      .'<h2>Import CSV</h2><p class="muted">One per line: <code>email,name</code>. Purchased/scraped lists are prohibited.</p>'
      .'<form method="post" enctype="multipart/form-data" class="form">'.csrf_field().'<input type="hidden" name="action" value="import">'
      .'<label>Paste CSV<textarea name="csv" rows="6" placeholder="asha@example.com,Asha"></textarea></label>'
      .'<label>…or upload CSV (max 1MB)<input type="file" name="csv_file" accept=".csv,text/csv"></label>'
      .'<label>List<select name="list_id">'.$listOpts.'</select></label><label>Consent source<input name="consent_source" required placeholder="e.g. in-store signup sheet 2026-01"></label>'
      .'<label class="check"><input type="checkbox" name="consent_attest" value="1" required> I attest every address gave permission to receive email</label>'
      .'<button class="btn">Import</button></form>',$user); exit;
}
if ($route === 'consent') {
    $s=own_row($db,'subscribers',(int)($_GET['id']??0),$uid);
    if(!$s){flash('Subscriber not found.','err');redirect('subscribers');}
    $st=$db->prepare("SELECT * FROM consent_events WHERE subscriber_id=? ORDER BY id DESC");$st->execute([$s['id']]);$rows='';
    foreach($st as $ev)$rows.='<tr><td>'.e($ev['event']).'</td><td>'.e($ev['source']).'</td><td>'.e($ev['created_at']).'</td></tr>';
    layout('Consent log','<h1>Consent log — '.e($s['email']).'</h1><p>Status: <span class="badge">'.e($s['status']).'</span></p>'
      .'<div class="tablewrap"><table><tr><th>Event</th><th>Source</th><th>When (UTC)</th></tr>'.($rows?:'<tr><td colspan="3">No events.</td></tr>').'</table></div>'
      .'<p><a href="?r=subscribers">← Subscribers</a></p>',$user); exit;
}

/* ---------- Segments ---------- */
if ($route === 'segments') {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        csrf_check();
        if(($_POST['action']??'')==='delete'){ $db->prepare("DELETE FROM segments WHERE id=? AND user_id=?")->execute([(int)$_POST['id'],$uid]); flash('Segment deleted.'); }
        else { $name=trim($_POST['name']??''); if($name===''){flash('Name required.','err');redirect('segments');}
            $db->prepare("INSERT INTO segments(user_id,name,list_id,status_filter,search_term) VALUES(?,?,?,?,?)")
               ->execute([$uid,$name,(int)($_POST['list_id']??0)?:null,$_POST['status_filter']??'subscribed',trim($_POST['search_term']??'')]);
            flash('Segment saved.'); }
        redirect('segments');
    }
    $lists=$db->prepare("SELECT * FROM lists WHERE user_id=?");$lists->execute([$uid]);$lists=$lists->fetchAll();
    $listNames=[];$listOpts='<option value="">All lists</option>';
    foreach($lists as $l){$listNames[$l['id']]=$l['name'];$listOpts.='<option value="'.$l['id'].'">'.e($l['name']).'</option>';}
    $st=$db->prepare("SELECT * FROM segments WHERE user_id=? ORDER BY id DESC");$st->execute([$uid]);$rows='';
    foreach($st as $g){$cnt=segment_count($db,$uid,$g['list_id']?(int)$g['list_id']:null,$g['status_filter'],$g['search_term']);
        $rows.='<tr><td>'.e($g['name']).'</td><td>'.e($listNames[$g['list_id']]??'All').'</td><td>'.e($g['status_filter']).'</td><td>'.e($g['search_term']).'</td><td>'.$cnt.'</td>'
        .'<td><form method="post" class="inline">'.csrf_field().'<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="'.$g['id'].'"><button class="linkbtn danger">Delete</button></form></td></tr>';}
    layout('Segments','<h1>Segments</h1><p class="muted">Saved audience filters with live counts.</p>'
      .'<form method="post" class="form inline-form">'.csrf_field().'<label>Name<input name="name" required></label>'
      .'<label>List<select name="list_id">'.$listOpts.'</select></label>'
      .'<label>Status<select name="status_filter"><option>subscribed</option><option>pending</option><option>unsubscribed</option><option>bounced</option></select></label>'
      .'<label>Search term<input name="search_term"></label><button class="btn">Save segment</button></form>'
      .'<div class="tablewrap"><table><tr><th>Name</th><th>List</th><th>Status</th><th>Term</th><th>Matches now</th><th></th></tr>'
      .($rows?:'<tr><td colspan="6">No segments yet.</td></tr>').'</table></div>',$user); exit;
}

/* ---------- Templates ---------- */
if ($route === 'templates') {
    $edit=null;
    if (isset($_GET['edit'])) $edit=own_row($db,'email_templates',(int)$_GET['edit'],$uid);
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        csrf_check();
        if(($_POST['action']??'')==='delete'){ $db->prepare("DELETE FROM email_templates WHERE id=? AND user_id=?")->execute([(int)$_POST['id'],$uid]); flash('Template deleted.'); redirect('templates'); }
        $name=trim($_POST['name']??''); if($name===''){flash('Name required.','err');redirect('templates');}
        $html=sanitize_html($_POST['html_body']??'');
        if(!empty($_POST['id']) && own_row($db,'email_templates',(int)$_POST['id'],$uid)){
            $db->prepare("UPDATE email_templates SET name=?,subject=?,html_body=?,text_body=? WHERE id=? AND user_id=?")
               ->execute([$name,trim($_POST['subject']??''),$html,$_POST['text_body']??'',(int)$_POST['id'],$uid]); flash('Template updated.');
        } else {
            $db->prepare("INSERT INTO email_templates(user_id,name,subject,html_body,text_body) VALUES(?,?,?,?,?)")
               ->execute([$uid,$name,trim($_POST['subject']??''),$html,$_POST['text_body']??'']); flash('Template created (HTML sanitized).');
        }
        redirect('templates');
    }
    $st=$db->prepare("SELECT * FROM email_templates WHERE user_id=? ORDER BY id DESC");$st->execute([$uid]);$rows='';
    foreach($st as $t)$rows.='<tr><td>'.e($t['name']).'</td><td>'.e($t['subject']).'</td><td>'.e($t['created_at']).'</td>'
      .'<td><a href="?r=templates&edit='.$t['id'].'">Edit</a> <a href="?r=template_preview&id='.$t['id'].'">Preview</a> '
      .'<form method="post" class="inline" onsubmit="return confirm(\'Delete template?\')">'.csrf_field().'<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="'.$t['id'].'"><button class="linkbtn danger">Delete</button></form></td></tr>';
    layout('Templates','<h1>Email templates</h1>'
      .'<form method="post" class="form">'.csrf_field().'<input type="hidden" name="id" value="'.e($edit['id']??'').'">'
      .'<label>Name<input name="name" required value="'.e($edit['name']??'').'"></label>'
      .'<label>Default subject<input name="subject" value="'.e($edit['subject']??'').'"></label>'
      .'<label>HTML body (scripts/handlers stripped)<textarea name="html_body" rows="8">'.e($edit['html_body']??'<p>Hello,</p><p>Your message here.</p>').'</textarea></label>'
      .'<label>Plain-text body<textarea name="text_body" rows="4">'.e($edit['text_body']??'').'</textarea></label>'
      .'<button class="btn">'.($edit?'Update':'Create').' template</button></form>'
      .'<div class="tablewrap"><table><tr><th>Name</th><th>Subject</th><th>Created</th><th></th></tr>'
      .($rows?:'<tr><td colspan="4">No templates yet.</td></tr>').'</table></div>',$user); exit;
}
if ($route === 'template_preview') {
    $t=own_row($db,'email_templates',(int)($_GET['id']??0),$uid);
    if(!$t){flash('Template not found.','err');redirect('templates');}
    layout('Preview','<h1>Preview: '.e($t['name']).'</h1><p><strong>Subject:</strong> '.e($t['subject']).'</p>'
      .'<div class="preview">'.sanitize_html($t['html_body']).'</div><p><a href="?r=templates">← Templates</a></p>',$user); exit;
}

/* ---------- Campaigns ---------- */
if ($route === 'campaigns') {
    $lists=$db->prepare("SELECT * FROM lists WHERE user_id=?");$lists->execute([$uid]);$lists=$lists->fetchAll();
    $tpls=$db->prepare("SELECT * FROM email_templates WHERE user_id=?");$tpls->execute([$uid]);$tpls=$tpls->fetchAll();
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        csrf_check(); $act=$_POST['action']??'create';
        if ($act==='create' || $act==='update') {
            $name=trim($_POST['name']??''); $subject=trim($_POST['subject']??'');
            $fromEmail=normalize_email($_POST['from_email']??'');
            if($name===''||$subject===''||!$fromEmail){flash('Name, subject and a valid From email are required.','err');redirect('campaigns');}
            $tplId=(int)($_POST['template_id']??0)?:null; $html=sanitize_html($_POST['html_body']??''); $text=$_POST['text_body']??'';
            if($tplId && trim($_POST['html_body']??'')===''){ $t=own_row($db,'email_templates',$tplId,$uid); if($t){$html=$t['html_body'];$text=$t['text_body'];} }
            $sched=trim($_POST['scheduled_at']??''); $status=$sched!==''?'scheduled':'draft';
            if($act==='update' && own_row($db,'email_campaigns',(int)$_POST['id'],$uid)){
                $c=own_row($db,'email_campaigns',(int)$_POST['id'],$uid);
                if(in_array($c['status'],['sent','sending'],true)){flash('Sent campaigns cannot be edited.','err');redirect('campaigns');}
                $db->prepare("UPDATE email_campaigns SET name=?,subject=?,from_name=?,from_email=?,template_id=?,list_id=?,html_body=?,text_body=?,status=?,scheduled_at=? WHERE id=? AND user_id=?")
                   ->execute([$name,$subject,trim($_POST['from_name']??''),$fromEmail,$tplId,(int)($_POST['list_id']??0)?:null,$html,$text,$status,$sched?:null,(int)$_POST['id'],$uid]);
                flash('Campaign updated ('.$status.').');
            } else {
                $db->prepare("INSERT INTO email_campaigns(user_id,name,subject,from_name,from_email,template_id,list_id,html_body,text_body,status,scheduled_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)")
                   ->execute([$uid,$name,$subject,trim($_POST['from_name']??''),$fromEmail,$tplId,(int)($_POST['list_id']??0)?:null,$html,$text,$status,$sched?:null]);
                flash('Campaign created ('.$status.').');
            }
        } elseif ($act==='queue' || $act==='process' || $act==='test' || $act==='cancel' || $act==='delete') {
            $id=(int)$_POST['id']; $c=own_row($db,'email_campaigns',$id,$uid);
            if(!$c){flash('Campaign not found.','err');redirect('campaigns');}
            if($act==='queue'){ $r=queue_campaign($db,$id,$uid);
                flash($r['ok']?"Queued: {$r['added']} new recipients (audience {$r['audience']}; suppressed/unsubscribed excluded).":$r['error'],$r['ok']?'ok':'err'); }
            if($act==='process'){ $r=process_campaign($db,$id,$uid,!empty($CONFIG['mail_enabled']),base_url());
                flash($r['ok']?"Processed: {$r['sent']} handed to mail transport, {$r['failed']} failed, {$r['skipped_suppressed']} skipped (suppressed). Status: {$r['status']}":$r['error'],$r['ok']?'ok':'err'); }
            if($act==='test'){
                $to=normalize_email($_POST['test_email']??'');
                if(!$to) flash('Enter a valid test email.','err');
                elseif(empty($CONFIG['mail_enabled'])) flash('Test NOT sent: no email provider/SMTP connected. Configure mail in config.php first.','err');
                else { $ok=mail($to,'[TEST] '.$c['subject'],sanitize_html($c['html_body']),
                        "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nFrom: ".preg_replace('/[\r\n]/','',$c['from_name'])." <".$c['from_email'].">\r\n");
                    flash($ok?'Test handed to mail transport for '.$to:'Mail transport rejected the test.',$ok?'ok':'err'); }
            }
            if($act==='cancel'){ $db->prepare("UPDATE email_campaigns SET status='cancelled' WHERE id=? AND user_id=? AND status NOT IN ('sent','sending')")->execute([$id,$uid]);
                $db->prepare("UPDATE recipients SET status='cancelled' WHERE campaign_id=? AND status='queued'")->execute([$id]); flash('Campaign canceled; queued recipients canceled.'); }
            if($act==='delete'){ $db->prepare("DELETE FROM recipients WHERE campaign_id=?")->execute([$id]);
                $db->prepare("DELETE FROM email_campaigns WHERE id=? AND user_id=?")->execute([$id,$uid]); flash('Campaign deleted.'); }
        }
        redirect('campaigns');
    }
    $edit=null; if(isset($_GET['edit'])) $edit=own_row($db,'email_campaigns',(int)$_GET['edit'],$uid);
    $listOpts='<option value="">— choose list —</option>';
    foreach($lists as $l)$listOpts.='<option '.(($edit['list_id']??null)==$l['id']?'selected':'').' value="'.$l['id'].'">'.e($l['name']).'</option>';
    $tplOpts='<option value="">— none / write below —</option>';
    foreach($tpls as $t)$tplOpts.='<option '.(($edit['template_id']??null)==$t['id']?'selected':'').' value="'.$t['id'].'">'.e($t['name']).'</option>';
    $page=max(1,(int)($_GET['page']??1));$per=10;
    $st=$db->prepare("SELECT COUNT(*) FROM email_campaigns WHERE user_id=?");$st->execute([$uid]);$total=(int)$st->fetchColumn();
    $st=$db->prepare("SELECT c.*,(SELECT COUNT(*) FROM recipients r WHERE r.campaign_id=c.id) rcpt FROM email_campaigns c WHERE c.user_id=? ORDER BY c.id DESC LIMIT $per OFFSET ".(($page-1)*$per));
    $st->execute([$uid]);$rows='';
    foreach($st as $c){
        $btn=function($act,$label,$extra='')use($c){return '<form method="post" class="inline">'.csrf_field().'<input type="hidden" name="action" value="'.$act.'"><input type="hidden" name="id" value="'.$c['id'].'">'.$extra.'<button class="linkbtn">'.$label.'</button></form> ';};
        $rows.='<tr><td>'.e($c['name']).'<br><small>'.e($c['subject']).'</small></td><td><span class="badge">'.e($c['status']).'</span></td>'
          .'<td>'.e($c['scheduled_at']??'—').'</td><td>'.$c['rcpt'].'</td><td>'
          .'<a href="?r=campaigns&edit='.$c['id'].'">Edit</a> <a href="?r=recipients&id='.$c['id'].'">Recipients</a> '
          .$btn('queue','Queue').$btn('process','Send now')
          .'<form method="post" class="inline">'.csrf_field().'<input type="hidden" name="action" value="test"><input type="hidden" name="id" value="'.$c['id'].'"><input type="email" name="test_email" placeholder="test@email" size="12"><button class="linkbtn">Test</button></form> '
          .$btn('cancel','Cancel')
          .'<form method="post" class="inline" onsubmit="return confirm(\'Delete campaign?\')">'.csrf_field().'<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="'.$c['id'].'"><button class="linkbtn danger">Delete</button></form>'
          .'</td></tr>';
    }
    layout('Campaigns','<h1>Campaigns</h1><p class="muted">Flow: create → queue (excludes suppressed/unsubscribed, no duplicates) → send now or schedule for cron. '
      .(!empty($CONFIG['mail_enabled'])?'Mail transport enabled.':'<strong>No provider connected — “Send now” will queue and mark blocked, never fake-send.</strong>').'</p>'
      .'<form method="post" class="form">'.csrf_field().'<input type="hidden" name="action" value="'.($edit?'update':'create').'"><input type="hidden" name="id" value="'.e($edit['id']??'').'">'
      .'<label>Campaign name<input name="name" required value="'.e($edit['name']??'').'"></label>'
      .'<label>Subject<input name="subject" required value="'.e($edit['subject']??'').'"></label>'
      .'<label>From name<input name="from_name" value="'.e($edit['from_name']??'').'"></label>'
      .'<label>From email (verified domain)<input type="email" name="from_email" required value="'.e($edit['from_email']??$user['email']).'"></label>'
      .'<label>List<select name="list_id">'.$listOpts.'</select></label>'
      .'<label>Template<select name="template_id">'.$tplOpts.'</select></label>'
      .'<label>HTML body (leave empty to use template)<textarea name="html_body" rows="6">'.e($edit['html_body']??'').'</textarea></label>'
      .'<label>Plain text<textarea name="text_body" rows="3">'.e($edit['text_body']??'').'</textarea></label>'
      .'<label>Schedule at (UTC, optional)<input type="datetime-local" name="scheduled_at" value="'.e(isset($edit['scheduled_at'])?str_replace(' ','T',substr($edit['scheduled_at'],0,16)):'').'"></label>'
      .'<button class="btn">'.($edit?'Update':'Create').' campaign</button></form>'
      .'<div class="tablewrap"><table><tr><th>Campaign</th><th>Status</th><th>Scheduled</th><th>Recipients</th><th>Actions</th></tr>'
      .($rows?:'<tr><td colspan="5">No campaigns yet.</td></tr>').'</table></div>'.pagination($page,$total,$per,'campaigns'),$user); exit;
}
if ($route === 'recipients') {
    $c=own_row($db,'email_campaigns',(int)($_GET['id']??0),$uid);
    if(!$c){flash('Campaign not found.','err');redirect('campaigns');}
    $st=$db->prepare("SELECT status,COUNT(*) n FROM recipients WHERE campaign_id=? GROUP BY status");$st->execute([$c['id']]);
    $sum='';foreach($st as $r)$sum.='<span class="badge">'.e($r['status']).': '.$r['n'].'</span> ';
    $page=max(1,(int)($_GET['page']??1));$per=25;
    $st=$db->prepare("SELECT COUNT(*) FROM recipients WHERE campaign_id=?");$st->execute([$c['id']]);$total=(int)$st->fetchColumn();
    $st=$db->prepare("SELECT * FROM recipients WHERE campaign_id=? ORDER BY id LIMIT $per OFFSET ".(($page-1)*$per));$st->execute([$c['id']]);$rows='';
    foreach($st as $r)$rows.='<tr><td>'.e($r['email']).'</td><td>'.e($r['status']).'</td><td>'.e($r['queued_at']).'</td><td>'.e($r['sent_at']??'—').'</td><td>'.e($r['error']).'</td></tr>';
    layout('Recipients','<h1>Recipients — '.e($c['name']).'</h1><p>'.$sum.'</p>'
      .'<div class="tablewrap"><table><tr><th>Email</th><th>State</th><th>Queued</th><th>Sent</th><th>Error</th></tr>'
      .($rows?:'<tr><td colspan="5">Not queued yet.</td></tr>').'</table></div>'
      .pagination($page,$total,$per,'recipients',['id'=>$c['id']]).'<p><a href="?r=campaigns">← Campaigns</a></p>',$user); exit;
}

/* ---------- Suppressions ---------- */
if ($route === 'suppressions') {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        csrf_check();
        if(($_POST['action']??'')==='remove'){ $db->prepare("DELETE FROM suppressions WHERE id=? AND user_id=?")->execute([(int)$_POST['id'],$uid]);
            flash('Suppression removed. Note: subscriber status is unchanged; re-subscribe only with fresh consent.'); }
        else { $email=normalize_email($_POST['email']??'');
            if($email){suppress($db,$uid,$email,trim($_POST['reason']??'manual'));flash('Suppressed '.$email);} else flash('Invalid email.','err'); }
        redirect('suppressions');
    }
    $search=trim($_GET['q']??'');$page=max(1,(int)($_GET['page']??1));$per=25;
    $where="user_id=?";$args=[$uid]; if($search!==''){$where.=" AND email LIKE ?";$args[]="%$search%";}
    $st=$db->prepare("SELECT COUNT(*) FROM suppressions WHERE $where");$st->execute($args);$total=(int)$st->fetchColumn();
    $st=$db->prepare("SELECT * FROM suppressions WHERE $where ORDER BY id DESC LIMIT $per OFFSET ".(($page-1)*$per));$st->execute($args);$rows='';
    foreach($st as $s)$rows.='<tr><td>'.e($s['email']).'</td><td>'.e($s['reason']).'</td><td>'.e($s['created_at']).'</td>'
      .'<td><form method="post" class="inline" onsubmit="return confirm(\'Remove suppression?\')">'.csrf_field().'<input type="hidden" name="action" value="remove"><input type="hidden" name="id" value="'.$s['id'].'"><button class="linkbtn danger">Remove</button></form></td></tr>';
    layout('Suppressions','<h1>Suppression list ('.$total.')</h1><p class="muted">These addresses are never emailed — checked at queue time and again at send time.</p>'
      .'<form method="get" class="inline-form"><input type="hidden" name="r" value="suppressions"><input name="q" placeholder="Search" value="'.e($search).'"><button class="btn ghost">Search</button></form>'
      .'<form method="post" class="form inline-form">'.csrf_field().'<label>Email<input type="email" name="email" required></label><label>Reason<input name="reason" value="manual"></label><button class="btn">Suppress</button></form>'
      .'<div class="tablewrap"><table><tr><th>Email</th><th>Reason</th><th>Since</th><th></th></tr>'
      .($rows?:'<tr><td colspan="4">No suppressions.</td></tr>').'</table></div>'.pagination($page,$total,$per,'suppressions',['q'=>$search]),$user); exit;
}

/* ---------- Reports ---------- */
if ($route === 'reports') {
    $st=$db->prepare("SELECT c.id,c.name,c.status,c.sent_at,
        SUM(CASE WHEN r.status IN ('sent','delivered','opened','clicked') THEN 1 ELSE 0 END) sent,
        SUM(CASE WHEN r.status='delivered' THEN 1 ELSE 0 END) delivered,
        SUM(CASE WHEN r.status='bounced' THEN 1 ELSE 0 END) bounced,
        SUM(CASE WHEN r.status='unsubscribed' THEN 1 ELSE 0 END) unsub,
        SUM(CASE WHEN r.status='queued' THEN 1 ELSE 0 END) queued,
        COUNT(r.id) total
        FROM email_campaigns c LEFT JOIN recipients r ON r.campaign_id=c.id WHERE c.user_id=? GROUP BY c.id ORDER BY c.id DESC");
    $st->execute([$uid]);$rows='';
    foreach($st as $r)$rows.='<tr><td><a href="?r=recipients&id='.$r['id'].'">'.e($r['name']).'</a></td><td>'.e($r['status']).'</td><td>'.$r['total'].'</td><td>'.($r['queued']??0).'</td><td>'.($r['sent']??0).'</td><td>'.($r['delivered']??0).'</td><td>'.($r['bounced']??0).'</td><td>'.($r['unsub']??0).'</td></tr>';
    $st=$db->prepare("SELECT d.* FROM delivery_events d JOIN email_campaigns c ON c.id=d.campaign_id WHERE c.user_id=? ORDER BY d.id DESC LIMIT 30");
    $st->execute([$uid]);$ev='';
    foreach($st as $d)$ev.='<tr><td>'.e($d['event']).'</td><td>'.e($d['email']).'</td><td>'.e($d['detail']).'</td><td>'.e($d['created_at']).'</td></tr>';
    layout('Reports','<h1>Reports</h1><p class="muted">“Sent” = handed to mail transport. “Delivered/bounced” only arrive via provider webhooks — never assumed.</p>'
      .'<div class="tablewrap"><table><tr><th>Campaign</th><th>Status</th><th>Recipients</th><th>Queued</th><th>Sent</th><th>Delivered</th><th>Bounced</th><th>Unsub</th></tr>'
      .($rows?:'<tr><td colspan="8">No campaigns yet.</td></tr>').'</table></div>'
      .'<h2>Recent delivery events</h2><div class="tablewrap"><table><tr><th>Event</th><th>Email</th><th>Detail</th><th>When</th></tr>'
      .($ev?:'<tr><td colspan="4">No events yet.</td></tr>').'</table></div>',$user); exit;
}

/* ---------- Settings ---------- */
if ($route === 'settings') {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        csrf_check(); $act=$_POST['action']??'';
        if($act==='profile'){ $db->prepare("UPDATE users SET name=? WHERE id=?")->execute([trim($_POST['name']??$user['name']),$uid]); flash('Profile saved.'); }
        if($act==='password'){
            $st=$db->prepare("SELECT password_hash FROM users WHERE id=?");$st->execute([$uid]);
            if(!password_verify($_POST['current']??'',$st->fetchColumn())) flash('Current password wrong.','err');
            elseif(mb_strlen($_POST['new']??'')<8) flash('New password must be 8+ chars.','err');
            else{$db->prepare("UPDATE users SET password_hash=? WHERE id=?")->execute([password_hash($_POST['new'],PASSWORD_DEFAULT),$uid]);flash('Password changed.');}
        }
        if($act==='delete_account' && ($_POST['confirm']??'')==='DELETE'){
            foreach(['list_members'] as $t){}
            $db->prepare("DELETE FROM list_members WHERE list_id IN (SELECT id FROM lists WHERE user_id=?)")->execute([$uid]);
            foreach(['lists','segments','email_templates','suppressions'] as $t) $db->prepare("DELETE FROM $t WHERE user_id=?")->execute([$uid]);
            $db->prepare("DELETE FROM recipients WHERE campaign_id IN (SELECT id FROM email_campaigns WHERE user_id=?)")->execute([$uid]);
            $db->prepare("DELETE FROM email_campaigns WHERE user_id=?")->execute([$uid]);
            $db->prepare("DELETE FROM consent_events WHERE subscriber_id IN (SELECT id FROM subscribers WHERE user_id=?)")->execute([$uid]);
            $db->prepare("DELETE FROM subscribers WHERE user_id=?")->execute([$uid]);
            $db->prepare("DELETE FROM users WHERE id=?")->execute([$uid]);
            session_destroy(); header('Location: ?r=home'); exit;
        }
        redirect('settings');
    }
    $plan=plans()[$user['plan']]??plans()['free'];
    layout('Settings','<h1>Settings</h1>'
      .'<div class="card"><h3>Plan</h3><p>'.e($plan['name']).' — '.number_format($plan['subscribers']).' subscribers, '.number_format($plan['sends_month']).' sends/month. '
      .'Sample pricing; <strong>no payment gateway connected</strong> — upgrades are done by admin until owner integrates billing.</p></div>'
      .'<div class="card"><h3>Email provider</h3><p>Status: '.(!empty($CONFIG['mail_enabled'])?'Enabled in config.php (PHP mail transport). Verify SPF/DKIM/DMARC on your sending domain.'
        :'<strong>Not connected.</strong> Set <code>mail_enabled</code> + SMTP in config.php / server mail, verify SPF/DKIM/DMARC, set <code>webhook_secret</code> for bounce webhooks. See README.').'</p>'
      .'<p>Webhook URL: <code>'.e(base_url()).'/?r=webhook</code> (POST JSON, header <code>X-Webhook-Secret</code>)</p></div>'
      .'<h2>Profile</h2><form method="post" class="form">'.csrf_field().'<input type="hidden" name="action" value="profile">'
      .'<label>Name<input name="name" value="'.e($user['name']).'"></label><label>Email<input value="'.e($user['email']).'" disabled></label><button class="btn">Save</button></form>'
      .'<h2>Change password</h2><form method="post" class="form">'.csrf_field().'<input type="hidden" name="action" value="password">'
      .'<label>Current<input type="password" name="current" required></label><label>New (8+)<input type="password" name="new" required minlength="8"></label><button class="btn">Change password</button></form>'
      .'<h2>Your data</h2><p><a href="?r=subscribers&export=csv">Export subscribers CSV</a></p>'
      .'<form method="post" class="form" onsubmit="return confirm(\'Permanently delete account and all data?\')">'.csrf_field().'<input type="hidden" name="action" value="delete_account">'
      .'<label>Type DELETE to confirm<input name="confirm"></label><button class="btn danger-btn">Delete account</button></form>',$user); exit;
}

/* ---------- Admin ---------- */
if ($route === 'admin') {
    if($user['role']!=='admin'){http_response_code(403);layout('Forbidden','<h1>403</h1><p>Admin only.</p>',$user);exit;}
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        csrf_check(); $id=(int)$_POST['id'];
        if(($_POST['action']??'')==='plan' && isset(plans()[$_POST['plan']??'']))
            $db->prepare("UPDATE users SET plan=? WHERE id=?")->execute([$_POST['plan'],$id]);
        if(($_POST['action']??'')==='role' && $id!==$uid)
            $db->prepare("UPDATE users SET role=? WHERE id=?")->execute([$_POST['role']==='admin'?'admin':'user',$id]);
        audit($db,$uid,'admin_change',"user $id ".$_POST['action']);
        flash('Updated.'); redirect('admin');
    }
    $counts=[];
    foreach(['users','subscribers','email_campaigns','recipients','suppressions'] as $t)
        $counts[$t]=(int)$db->query("SELECT COUNT(*) FROM $t")->fetchColumn();
    $st=$db->query("SELECT u.*,(SELECT COUNT(*) FROM subscribers s WHERE s.user_id=u.id) subs FROM users u ORDER BY u.id");$rows='';
    foreach($st as $u){
        $planOpts='';foreach(plans() as $k=>$p)$planOpts.='<option '.($u['plan']===$k?'selected':'').' value="'.$k.'">'.e($p['name']).'</option>';
        $rows.='<tr><td>'.e($u['name']).'<br><small>'.e($u['email']).'</small></td><td>'.e($u['role']).'</td><td>'.$u['subs'].'</td>'
          .'<td><form method="post" class="inline">'.csrf_field().'<input type="hidden" name="action" value="plan"><input type="hidden" name="id" value="'.$u['id'].'"><select name="plan">'.$planOpts.'</select><button class="linkbtn">Set plan</button></form></td>'
          .'<td><form method="post" class="inline">'.csrf_field().'<input type="hidden" name="action" value="role"><input type="hidden" name="id" value="'.$u['id'].'"><select name="role"><option '.($u['role']==='user'?'selected':'').'>user</option><option '.($u['role']==='admin'?'selected':'').'>admin</option></select><button class="linkbtn">Set role</button></form></td></tr>';
    }
    $st=$db->query("SELECT * FROM audit_logs ORDER BY id DESC LIMIT 30");$log='';
    foreach($st as $a)$log.='<tr><td>'.e($a['action']).'</td><td>'.e($a['detail']).'</td><td>'.e($a['user_id']??'').'</td><td>'.e($a['created_at']).'</td></tr>';
    $h='<h1>Admin</h1><div class="grid">';
    foreach($counts as $t=>$v)$h.='<div class="card stat"><span>'.$v.'</span><p>'.e($t).'</p></div>';
    $h.='</div><p class="muted">Mail provider: '.(!empty($CONFIG['mail_enabled'])?'enabled':'NOT connected').' · Webhook secret: '.(!empty($CONFIG['webhook_secret'])?'set':'NOT set').' · Payments: NOT connected (sample plans).</p>'
      .'<div class="tablewrap"><table><tr><th>User</th><th>Role</th><th>Subscribers</th><th>Plan</th><th>Role change</th></tr>'.$rows.'</table></div>'
      .'<h2>Audit log</h2><div class="tablewrap"><table><tr><th>Action</th><th>Detail</th><th>User</th><th>When</th></tr>'.($log?:'<tr><td colspan="4">Empty.</td></tr>').'</table></div>';
    layout('Admin',$h,$user); exit;
}

http_response_code(404);
layout('Not found','<h1>404</h1><p>Page not found. <a href="?r=dashboard">Go to dashboard</a></p>',$user);
