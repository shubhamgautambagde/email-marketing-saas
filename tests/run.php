<?php
declare(strict_types=1);
/* Run: php tests/run.php  (in-memory SQLite, no network, no real email) */
require dirname(__DIR__) . '/app/core.php';
$pass=0;$fail=0;
function check(string $name,bool $cond):void{global $pass,$fail;if($cond){$pass++;echo "PASS $name\n";}else{$fail++;echo "FAIL $name\n";}}

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
create_schema_sqlite($db);

// auth / users
$r=create_user($db,'Admin','Admin@Example.com','password123');
check('first user is admin',$r['ok']&&$r['role']==='admin'); $uid=$r['id'];
$r2=create_user($db,'Two','two@example.com','password123');
check('second user is user',$r2['ok']&&$r2['role']==='user');
check('duplicate email rejected',!create_user($db,'X','admin@example.com','password123')['ok']);
check('short password rejected',!create_user($db,'X','x@example.com','short')['ok']);

// html sanitizer
$dirty='<p onclick="evil()">Hi<script>alert(1)</script><a href="javascript:alert(1)">x</a><a href="https://example.com">ok</a></p>';
$clean=sanitize_html($dirty);
check('sanitizer strips script',strpos($clean,'<script')===false);
check('sanitizer strips onclick',strpos($clean,'onclick')===false);
check('sanitizer blocks javascript: href',strpos($clean,'javascript:')===false);
check('sanitizer keeps https link',strpos($clean,'https://example.com')!==false);

// lists + subscribers + consent
$db->prepare("INSERT INTO lists(user_id,name) VALUES(?,?)")->execute([$uid,'Newsletter']); $list=(int)$db->lastInsertId();
$a=add_subscriber($db,$uid,'Asha@Example.com','Asha','website form',true,$list);
check('confirmed subscriber subscribed',$a['ok']&&$a['status']==='subscribed');
$b=add_subscriber($db,$uid,'pending@example.com','P','website form',false,$list);
check('unconfirmed subscriber pending',$b['ok']&&$b['status']==='pending');
check('invalid email rejected',!add_subscriber($db,$uid,'not-an-email','','x',true)['ok']);
$c=confirm_by_token($db,$b['token']);
check('double opt-in confirm works',$c['ok']);
check('confirm idempotent',confirm_by_token($db,$b['token'])['ok']);

// suppression: never subscribe / never send
suppress($db,$uid,'blocked@example.com','manual');
check('suppressed address cannot subscribe',!add_subscriber($db,$uid,'blocked@example.com','','x',true)['ok']);

// campaign queue excludes unsubscribed/suppressed, no duplicates
$d=add_subscriber($db,$uid,'gone@example.com','G','form',true,$list);
unsubscribe_by_token($db,$d['token']);
check('unsubscribe works + suppresses',is_suppressed($db,$uid,'gone@example.com'));
$db->prepare("INSERT INTO email_campaigns(user_id,name,subject,from_name,from_email,list_id,html_body) VALUES(?,?,?,?,?,?,?)")
   ->execute([$uid,'Launch','Hello','Sender','sender@example.com',$list,'<p>Hi</p>']);
$camp=(int)$db->lastInsertId();
$q=queue_campaign($db,$camp,$uid);
check('queue adds only subscribed non-suppressed (2)',$q['ok']&&$q['added']===2);
$q2=queue_campaign($db,$camp,$uid);
check('re-queue adds no duplicates',$q2['ok']&&$q2['added']===0);
$emails=$db->query("SELECT email FROM recipients WHERE campaign_id=$camp ORDER BY email")->fetchAll(PDO::FETCH_COLUMN);
check('gone@example.com not a recipient',!in_array('gone@example.com',$emails,true));

// no provider: blocked, nothing sent, no fake success
$p=process_campaign($db,$camp,$uid,false,'https://example.com');
check('no provider => blocked, not sent',!$p['ok']&&!empty($p['blocked']));
check('campaign marked blocked_no_provider',$db->query("SELECT status FROM email_campaigns WHERE id=$camp")->fetchColumn()==='blocked_no_provider');
check('recipients still queued',(int)$db->query("SELECT COUNT(*) FROM recipients WHERE campaign_id=$camp AND status='queued'")->fetchColumn()===2);

// with injected fake transport (test double): sends, includes unsubscribe, skips newly suppressed
$sentTo=[];$unsubSeen=false;
$sender=function($to,$subj,$html,$fn,$fe,$unsub)use(&$sentTo,&$unsubSeen){$sentTo[]=$to;if(strpos($html,'Unsubscribe')!==false&&$unsub!=='')$unsubSeen=true;return true;};
// suppress asha after queuing -> must be skipped at send time
suppress($db,$uid,'asha@example.com','manual');
$p2=process_campaign($db,$camp,$uid,true,'https://example.com',$sender);
check('process sends 1, skips 1 suppressed',$p2['ok']&&$p2['sent']===1&&$p2['skipped_suppressed']===1);
check('suppressed never handed to transport',!in_array('asha@example.com',$sentTo,true));
check('unsubscribe link included',$unsubSeen);
check('campaign sent after drain',$db->query("SELECT status FROM email_campaigns WHERE id=$camp")->fetchColumn()==='sent');
check('re-queue sent campaign prevented',!queue_campaign($db,$camp,$uid)['ok']);

// webhook bounce/complaint + idempotency
$w=handle_webhook_event($db,'evt-1','hard_bounce','pending@example.com',$camp);
check('bounce webhook ok',$w['ok']&&!$w['duplicate']);
check('bounced subscriber suppressed',is_suppressed($db,$uid,'pending@example.com'));
check('subscriber status bounced',$db->query("SELECT status FROM subscribers WHERE email='pending@example.com'")->fetchColumn()==='bounced');
$w2=handle_webhook_event($db,'evt-1','hard_bounce','pending@example.com',$camp);
check('duplicate webhook idempotent',$w2['ok']&&$w2['duplicate']);

// segment count + ownership isolation
check('segment count subscribed=1 (asha still subscribed status, pending bounced)',segment_count($db,$uid,$list,'subscribed','')===1);
$qOther=queue_campaign($db,$camp,$r2['id']);
check('cross-tenant campaign access denied',!$qOther['ok']);

echo "\n$pass passed, $fail failed\n";
exit($fail?1:0);
