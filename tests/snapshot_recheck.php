<?php
use think\facade\Db;
use addon\six_client_care\service\Catalog;
require __DIR__.'/delivery.php';
Catalog::setLiveDelivery(true);
date_default_timezone_set('Asia/Shanghai');
Db::$pdo->exec("CREATE TABLE host(id INTEGER,client_id INTEGER,product_id INTEGER,server_id INTEGER,status TEXT,is_delete INTEGER,is_sub INTEGER,name TEXT,due_time INTEGER);
CREATE TABLE product(id INTEGER,name TEXT,product_group_id INTEGER);
CREATE TABLE product_group(id INTEGER,parent_id INTEGER);
CREATE TABLE server(id INTEGER,module TEXT);
CREATE TABLE upstream_product(id INTEGER,product_id INTEGER,mode TEXT,res_module TEXT);
INSERT INTO host VALUES(1,101,77,1,'Active',0,0,'test',0);
INSERT INTO product VALUES(77,'test cloud',1);");
$r=array_replace($inbox,['granularity'=>'host','body'=>'<p>到期时间 @var(product_due_time)</p>']);
$bad=0;
foreach(['stable','renew'] as $key){
    Db::$pdo->exec('UPDATE host SET due_time='.strtotime('2027-01-01 12:00:00'));
    $i=$queue($r);
    if($key==='renew')Db::$pdo->exec('UPDATE host SET due_time='.strtotime('2027-02-01 12:00:00'));
    $engine->deliver($i,0);
    $body=Db::name('addon_six_client_care_message')->where('delivery_id',$i)->value('body');
    $ok=$key==='stable'?strpos((string)$body,'2027-01-01')!==false:($status($i)==='skipped'||strpos((string)$body,'2027-02-01')!==false);
    echo "CHECK $key status=".$status($i)." ".strip_tags((string)$body)." ".($ok?'PASS':'FAIL').PHP_EOL;
    if(!$ok)$bad++;
}
foreach(['name','count','same','unrelated'] as $key){
    $t=$r;
    $t['body']=$key==='count' ? '数量 @var(matched_product_count)' : '商品 @var(product_name)';
    $i=$queue($t);
    if($key==='name') Db::$pdo->exec("UPDATE product SET name='other'");
    if($key==='count') Db::$pdo->exec("INSERT INTO host VALUES(2,101,77,1,'Active',0,0,'second',0)");
    if($key==='unrelated')Db::$pdo->exec('UPDATE host SET due_time=0');
    $engine->deliver($i,0);
    $ok=$status($i)===(in_array($key,['name','count'],true)?'skipped':'inbox');
    echo "CHECK $key status=".$status($i)." ".($ok?'PASS':'FAIL').PHP_EOL;
    if(!$ok)$bad++;
    Db::$pdo->exec("DELETE FROM host WHERE id=2");
}
exit($bad);
