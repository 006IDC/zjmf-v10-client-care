<?php
use think\facade\Db;
use app\common\logic\EmailLogic;
use addon\six_client_care\service\Catalog;
require __DIR__.'/delivery.php';
Catalog::setLiveDelivery(true);
EmailLogic::$fail=false;
$bad=0;
foreach(['control','early_off','during_off','during_change','during_disable'] as $case){
    Db::$pdo->exec("UPDATE client SET receive_email=1,email='ada@example.invalid',status=1 WHERE id=101");
    $testId=$queue($email);
    $before=count(EmailLogic::$messages);
    if($case==='early_off') Db::$pdo->exec('UPDATE client SET receive_email=0 WHERE id=101');
    $duringHook=static function() use($case){
        if($case==='during_off') Db::$pdo->exec('UPDATE client SET receive_email=0 WHERE id=101');
        if($case==='during_change') Db::$pdo->exec("UPDATE client SET email='new@example.invalid' WHERE id=101");
        if($case==='during_disable') Db::$pdo->exec('UPDATE client SET status=0 WHERE id=101');
    };
    $engine->deliver($testId,0);$engine->deliver($testId,0);unset($duringHook);
    $n=count(EmailLogic::$messages)-$before;
    $sentOld=$n && EmailLogic::$messages[$before]['email']==='ada@example.invalid';
    $ok=$case==='control' ? $n===1 && $sentOld && $status($testId)==='accepted' : $n===0 && $status($testId)==='skipped';
    echo "CHECK $case mock_calls=$n original_address=".(int)$sentOld." status=".$status($testId)." ".($ok?'PASS':'FAIL').PHP_EOL;
    if(!$ok) $bad++;
}
exit($bad);
