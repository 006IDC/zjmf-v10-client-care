<?php
/** Exercise the real scheduler against the small SQLite V10 query fixture. */
require __DIR__.'/delivery.php';

use addon\six_client_care\service\Rules;
use think\facade\Db;

$pdo=Db::$pdo;
$insert=$pdo->prepare('INSERT INTO client VALUES (?,?,?,?,?,?,?,?)');
$pdo->beginTransaction();
for($id=1001;$id<=1500;++$id) $insert->execute([$id,'Client'.$id,1,'Example','client'.$id.'@example.invalid',1,1,1]);
$pdo->commit();

$makeRun=static function(array $payload,int $window): int {
    $payload['schedule']['dispatch_window_minutes']=$window;
    $draft=Rules::save($payload);
    $rule=Rules::change((int)$draft['id'],(int)$draft['version'],'enabled');
    $now=time();
    return Db::name('addon_six_client_care_run')->insertGetId([
        'rule_id'=>$rule['id'],'scheduled_at'=>$now,'rule_version'=>$rule['version'],
        'snapshot'=>json_encode($rule,JSON_UNESCAPED_UNICODE),'status'=>'building',
        'cursor_id'=>0,'cutoff_id'=>(int)Db::name('client')->max('id'),
        'created_at'=>$now,'finished_at'=>0,'reason'=>'',
    ]);
};

$large=$inbox;
$large['filters']=['client_ids'=>range(1001,1500)];
$small=$inbox;
$small['filters']=['client_ids'=>[102]];
$largeRun=$makeRun($large,5);
$smallRun=$makeRun($small,5);
$engine->tick();
check((int)Db::name('addon_six_client_care_delivery')->where('run_id',$smallRun)->where('queued_at','>',0)->count()===1,
    'small ready run reaches the native queue while a 500-client run is building');
for($i=0;$i<5;++$i) $engine->tick();
$largeQueued=(int)Db::name('addon_six_client_care_delivery')->where('run_id',$largeRun)->where('queued_at','>',0)->count();
check($largeQueued===500,
    '500-client run is queued before its five-minute cutoff (queued '.$largeQueued.')');

$preview=Rules::preview($large+['page'=>2,'limit'=>20,'sample_client_id'=>1200]);
check($preview['total_clients']===500 && $preview['total_messages']===500
    && count($preview['list'])===20 && $preview['list'][0]['client_id']===1021
    && $preview['preview']['title']==='Hello Client1200',
    'second preview page retains exact totals and the selected rendered sample');

$pdo->beginTransaction();
for($id=2001;$id<=8000;++$id) $insert->execute([$id,'Client'.$id,1,'Example','client'.$id.'@example.invalid',1,time(),1]);
$pdo->commit();
$bulk=$inbox;
$bulk['filters']=['registered_from'=>date('Y-m-d')];
$bulkPreview=Rules::preview($bulk+['page'=>2,'limit'=>20,'sample_client_id'=>7500]);
check($bulkPreview['total_clients']===6000 && $bulkPreview['total_messages']===6000
    && $bulkPreview['list'][0]['client_id']===2021
    && $bulkPreview['preview']['title']==='Hello Client7500',
    '6000-client second preview page computes exact totals and renders the requested sample');
$bulkRun=$makeRun($bulk,60);
for($i=0;$i<45;++$i) $engine->tick();
check((int)Db::name('addon_six_client_care_delivery')->where('run_id',$bulkRun)->count()===6000
    && (int)Db::name('addon_six_client_care_delivery')->where('run_id',$bulkRun)->where('queued_at','>',0)->count()===6000,
    '6000-client occurrence is fully enqueued within the 60-minute window');
echo "QUEUE_CAPACITY_PASS\n";
