<?php
require_once __DIR__.'/../six_client_care/service/Schedule.php';
require_once __DIR__.'/../six_client_care/service/Content.php';
use addon\six_client_care\service\Schedule;
use addon\six_client_care\service\Content;
function ok($condition,$message){if(!$condition)throw new Exception($message);echo "PASS $message\n";}
function rejects(callable $call,$message){try{$call();}catch(InvalidArgumentException $e){ok(true,$message);return;}throw new Exception($message.' was accepted');}
function stamps(array $items,$timezone='Asia/Shanghai'){return array_map(function($t)use($timezone){return (new DateTimeImmutable('@'.$t))->setTimezone(new DateTimeZone($timezone))->format('Y-m-d H:i');},$items);}
date_default_timezone_set('Asia/Shanghai');
$base=['kind'=>'daily','start_date'=>'2024-01-01','end_date'=>'','time'=>'09:00'];
ok(Schedule::normalize($base)['timezone']==='Asia/Shanghai','missing timezone uses server timezone');
ok(stamps(Schedule::preview($base,strtotime('2024-01-01 09:00'),2))===['2024-01-02 09:00','2024-01-03 09:00'],'exclusive cursor; no repeated same trigger');
$monthly=array_merge($base,['kind'=>'monthly','month_day'=>31]);
ok(stamps(Schedule::preview($monthly,strtotime('2024-01-01'),3))===['2024-01-31 09:00','2024-02-29 09:00','2024-03-31 09:00'],'month-end clamp and leap year');
$weekly=array_merge($base,['kind'=>'weekly','weekdays'=>[7,1,1]]);
ok(stamps(Schedule::preview($weekly,strtotime('2024-01-01 09:00'),3))===['2024-01-07 09:00','2024-01-08 09:00','2024-01-14 09:00'],'weekly ordering and deduplication');
$interval=array_merge($base,['kind'=>'interval','start_date'=>'2023-12-30','interval_days'=>3]);
ok(stamps(Schedule::preview($interval,strtotime('2023-12-29'),3))===['2023-12-30 09:00','2024-01-02 09:00','2024-01-05 09:00'],'interval crosses year using anchor date');
ok(Schedule::next(array_merge($base,['end_date'=>'2024-01-01']),strtotime('2024-01-01 09:00'))===null,'end date is inclusive and expires');
ok(Schedule::next(array_merge($base,['kind'=>'once']),strtotime('2024-01-02'))===null,'past once does not catch up');
$dst=array_merge($base,['start_date'=>'2024-03-10','time'=>'02:30','timezone'=>'America/New_York']);
ok(stamps(Schedule::preview($dst,strtotime('2024-03-10 UTC'),1),'America/New_York')===['2024-03-11 02:30'],'nonexistent DST wall time skipped');
$longDst=array_merge($dst,['kind'=>'interval','start_date'=>'2026-03-14','interval_days'=>365]);
$longAfter=(new DateTimeImmutable('2026-03-14 02:30',new DateTimeZone('America/New_York')))->getTimestamp();
ok(stamps(Schedule::preview($longDst,$longAfter,1),'America/New_York')===['2028-03-13 02:30'],
    '365-day interval survives a skipped DST occurrence');
foreach([['start_date'=>'2024-02-30'],['timezone'=>'No/Such'],['time'=>'24:00'],['kind'=>'weekly','weekdays'=>[]],['kind'=>'interval','interval_days'=>0],['dispatch_window_minutes'=>1]] as $bad)rejects(function()use($base,$bad){Schedule::normalize(array_merge($base,$bad));},'reject schedule '.json_encode($bad));
ok(Content::variables('@var(client_id) @var(client_id)')===['client_id'],'variable deduplication');
ok(Content::render('@var(client_username)',['client_username'=>'@var(client_id)'],false)==='@var(client_id)','replacement occurs once');
ok(Content::render('<p>@var(client_username)</p>',['client_username'=>'<img src=x onerror=alert(1)>'],true)==='<p>&lt;img src=x onerror=alert(1)&gt;</p>','customer variable escaped');
$clean=Content::sanitize('<p onclick="x()">你好<strong>客户</strong></p><script>attack()</script><svg><a href="javascript:x">bad</a></svg><a href="java&#10;script:x">bad link</a><a href="https://example.com">safe</a><span>保留文字</span>');
ok(strpos($clean,'onclick')===false&&strpos($clean,'attack')===false&&strpos($clean,'javascript')===false&&strpos($clean,'svg')===false,'active HTML and unsafe links removed');
ok(strpos($clean,'你好<strong>客户</strong>')!==false&&strpos($clean,'保留文字')!==false&&strpos($clean,'https://example.com')!==false,'safe structure and Chinese retained');
ok(Content::sanitize($clean)===$clean,'sanitizer idempotent');
rejects(function(){Content::validate('@var(product_id)','hello','inbox','client');},'client granularity rejects single-product variables');
rejects(function(){Content::render('@var(unknown)',[],true);},'unknown variables fail closed');
rejects(function(){Content::validate('标题','@var(client id)','inbox','client');},'malformed variable rejected');
rejects(function(){Content::validate('标题','<script>x</script>','email','client');},'empty sanitized body rejected');
rejects(function(){Content::validate("title\r\nBcc:x",'text','email','client');},'title header control characters rejected');
echo "DOMAIN_PASS\n";
