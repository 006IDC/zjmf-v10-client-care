<?php
/** Isolated V10 role check. All synthetic addresses use .invalid. */
declare(strict_types=1);
if (PHP_SAPI!=='cli' || count($argv)!==2) { fwrite(STDERR,"Usage: php tests/native_http.php ISOLATED_ROOT\n"); exit(2); }
$root=realpath($argv[1]); $base=rtrim((string)getenv('V10_TEST_BASE'),'/');
if ($root!=='/dev/shm/006idc-public-v10-remediation-20261210/10.7.5'
    || $base!=='http://127.0.0.1:18995' || !is_file($root.'/config.php')
    || !is_file($root.'/config/database.php')) { fwrite(STDERR,"Refusing non-isolated host\n"); exit(2); }
$admin=(string)getenv('V10_TEST_ADMIN_JWT');
if (substr_count($admin,'.')!==2 || substr_count((string)getenv('V10_TEST_CLIENT_JWT'),'.')!==2) {
    fwrite(STDERR,"Isolated admin and client JWT required\n"); exit(2);
}
if (getenv('V10_TEST_SYNTHETIC_NOTICES')!=='1') {
    fwrite(STDERR,"Confirm local synthetic notice sink before creating test admins\n"); exit(2);
}
require $root.'/config.php'; require $root.'/vendor/autoload.php';
$native=require $root.'/config/database.php'; $db=$native['connections']['mysql'];
$dbName=(string)$db['database']; $dbHost=(string)$db['hostname']; $dbPort=(string)$db['hostport'];
if (!preg_match('/^v10_public_[A-Za-z0-9_]+$/D',$dbName)
    || !in_array($dbHost,['127.0.0.1','localhost'],true)
    || (string)getenv('V10_TEST_DB_PORT')==='' || $dbPort!==(string)getenv('V10_TEST_DB_PORT')) {
    fwrite(STDERR,"Refusing database outside explicit isolated port/name\n"); exit(2);
}
$prefix=(string)$db['prefix'];
if (!preg_match('/^[A-Za-z0-9_]+$/D',$prefix)) { fwrite(STDERR,"Invalid table prefix\n"); exit(2); }
$request=static function(string $method,string $path,?string $jwt=null,?array $body=null) use($base):array {
    $ch=curl_init($base.$path);
    $headers=['Content-Type: application/json','Accept: application/json'];
    if ($jwt!==null) $headers[]='Authorization: Bearer '.$jwt;
    curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>15,CURLOPT_HTTPHEADER=>$headers]);
    if ($body!==null) curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($body,JSON_THROW_ON_ERROR));
    $raw=curl_exec($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    $json=is_string($raw)?json_decode($raw,true):null;
    if (!is_array($json)) throw new RuntimeException("Invalid JSON at {$method} {$path}, HTTP {$http}");
    return [$http,$json];
};
$ok=static function(array $response,string $label):array {
    [$http,$json]=$response;
    if ($http!==200 || (int)($json['status']??0)!==200) throw new RuntimeException("{$label} failed: HTTP {$http}, API ".(int)($json['status']??0));
    return (array)($json['data']??[]);
};
try {
    $dsn='mysql:host='.$dbHost.';port='.$dbPort.';dbname='.$dbName.';charset='.$db['charset'];
    $pdo=new PDO($dsn,$db['username'],$db['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>5]);
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    $query='SELECT a.id,r.name FROM '.$prefix.'auth a JOIN '.$prefix.'auth_rule_link l ON l.auth_id=a.id JOIN '.$prefix.'auth_rule r ON r.id=l.auth_rule_id';
    $auth=$pdo->query($query)->fetchAll(PDO::FETCH_ASSOC);
    $allowed=[]; $coreIds=[]; $seen=[];
    foreach ($auth as $row) {
        $name=(string)$row['name']; $id=(int)$row['id'];
        if (strpos($name,'addon\\six_voucher\\controller\\AdminController::')===0
            || strpos($name,'addon\\six_customer_grade\\controller\\GradeController::')===0
            || strpos($name,'addon\\six_client_care\\controller\\AdminController::')===0) {
            $allowed[$id]=true; $seen[$name]=true;
        } elseif (strpos($name,'addon\\')!==0) $coreIds[$id]=true;
    }
    foreach (['addon\\six_voucher\\controller\\AdminController::programs',
        'addon\\six_customer_grade\\controller\\GradeController::gradeList',
        'addon\\six_client_care\\controller\\AdminController::metadata',
        'addon\\six_client_care\\controller\\AdminController::create'] as $required) {
        if (!isset($seen[$required])) throw new RuntimeException('Native auth rule missing');
    }
    $ordinary=null;
    foreach (array_keys($coreIds) as $id) if (!isset($allowed[$id])) { $ordinary=$id; break; }
    if ($ordinary===null) throw new RuntimeException('No core auth entry for denied role');
    $marker='v10-native-'.bin2hex(random_bytes(4)); $api='/hgeihssx/v1'; $roles=[];
    foreach (['allowed'=>array_keys($allowed),'denied'=>[$ordinary]] as $kind=>$ids) {
        $name=$marker.'-'.$kind;
        $ok($request('POST',$api.'/admin/role',$admin,['name'=>$name,'description'=>'isolated synthetic permission test','auth'=>$ids,'auth_widget'=>[]]),'create role');
        $stmt=$pdo->prepare('SELECT id FROM '.$prefix.'admin_role WHERE name=? ORDER BY id DESC LIMIT 1'); $stmt->execute([$name]);
        $roles[$kind]=(int)$stmt->fetchColumn();
        if ($roles[$kind]<2) throw new RuntimeException('Created role not found');
    }
    $accounts=[];
    foreach ($roles as $kind=>$roleId) {
        $name=$marker.'-'.$kind; $password=bin2hex(random_bytes(12));
        $ok($request('POST',$api.'/admin',$admin,['name'=>$name,'password'=>$password,'repassword'=>$password,
            'email'=>$name.'@example.invalid','nickname'=>$kind,'role_id'=>$roleId]),'create admin');
        $stmt=$pdo->prepare('SELECT id FROM '.$prefix.'admin WHERE name=? ORDER BY id DESC LIMIT 1'); $stmt->execute([$name]);
        $id=(int)$stmt->fetchColumn(); if ($id<2) throw new RuntimeException('Created admin not found');
        $login=$ok($request('POST',$api.'/login',null,['name'=>$name,'password'=>$password,'remember_password'=>0]),'synthetic login');
        $jwt=(string)($login['jwt']??''); if (substr_count($jwt,'.')!==2) throw new RuntimeException('Synthetic JWT missing');
        $accounts[$kind]=['id'=>$id,'jwt'=>$jwt]; unset($password);
    }
    foreach (['/six_voucher_basic/programs','/customer_grade/grade','/six_client_care/metadata'] as $path) {
        $ok($request('GET',$api.$path,$accounts['allowed']['jwt']),'allowed view');
        $denied=$request('GET',$api.$path,$accounts['denied']['jwt']);
        if ((int)($denied[1]['status']??0)===200) throw new RuntimeException('Denied role unexpectedly allowed');
    }
    // The direct segment uses the installed native Db and the plugin's real Engine.
    date_default_timezone_set('Asia/Shanghai');
    if (!defined('IDCSMART_ROOT')) define('IDCSMART_ROOT',$root.'/');
    if (!defined('WEB_ROOT')) define('WEB_ROOT',$root.'/public/');
    if (!defined('UPLOAD_DEFAULT')) define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
    $app=new \think\App($root); $app->initialize();
    $Db=\think\facade\Db::class;
    $ruleTable='addon_six_client_care_rule'; $runTable='addon_six_client_care_run';
    $deliveryTable='addon_six_client_care_delivery'; $messageTable='addon_six_client_care_message';
    if (\addon\six_client_care\service\Catalog::liveDelivery()) throw new RuntimeException('Care mode must start in simulation');
    $schedule=['kind'=>'once','start_date'=>date('Y-m-d',time()+86400),'end_date'=>'',
        'time'=>'12:00','timezone'=>'Asia/Shanghai','dispatch_window_minutes'=>60];
    $payload=['title'=>'合成关怀 '.bin2hex(random_bytes(4)),'channel'=>'inbox',
        'body'=>'<p>合成站内信验收</p>','granularity'=>'client',
        'filters'=>['client_ids'=>[1]],'schedule'=>$schedule,'enable'=>true];
    $createRule=static function(string $jwt) use($request,$ok,$api,$payload):array {
        return $ok($request('POST',$api.'/six_client_care/rules',$jwt,$payload),'create care rule');
    };
    $engine=new class extends \addon\six_client_care\service\Engine {
        public function startAt(int $id,int $now):void { $checked=null; $this->start($id,$now,$checked); }
        public function buildId(int $id):void { $this->build($id); }
    };
    $prepare=static function(array $rule,int $lag) use($Db,$ruleTable,$runTable,$engine):array {
        $id=(int)($rule['id']??0); if ($id<1) throw new RuntimeException('Care rule ID missing');
        $scheduled=time()-$lag;
        $Db::name($ruleTable)->where('id',$id)->update(['next_run_at'=>$scheduled]);
        $engine->startAt($id,time());
        $run=$Db::name($runTable)->where('rule_id',$id)->where('scheduled_at',$scheduled)->find();
        if (!$run) throw new RuntimeException('Engine did not record due occurrence');
        return $run;
    };
    $lateRule=$createRule($admin);
    $late=$prepare($lateRule,180);
    if ($late['status']!=='building') throw new RuntimeException('180-second occurrence missed inside 60-minute window');
    $engine->buildId((int)$late['id']);
    $pending=$Db::name($deliveryTable)->where('run_id',$late['id'])->where('client_id',1)->find();
    if (!$pending || $pending['status']!=='pending') throw new RuntimeException('Within-window inbox delivery was not built');
    // This one-off occurrence is complete; keep the synthetic rule from becoming new live work.
    $Db::name($ruleTable)->where('id',(int)$lateRule['id'])->update(['status'=>'ended','next_run_at'=>0]);
    (new \addon\six_client_care\SixClientCare())->upgrade();
    $afterUpgrade=$Db::name($deliveryTable)->where('id',$pending['id'])->find();
    if (!$afterUpgrade || $afterUpgrade['status']!=='pending') throw new RuntimeException('Compatible upgrade lost pending delivery');
    if ($Db::name($deliveryTable)->where('id','<>',$pending['id'])->whereIn('status',['pending','sending'])->count()
        || $Db::name($ruleTable)->where('status','enabled')->count()) {
        throw new RuntimeException('Other active care work prevents safe mode flip');
    }
    \addon\six_client_care\service\Catalog::setLiveDelivery(true);
    try {
        $engine->deliver((int)$pending['id'],0);
    } finally {
        \addon\six_client_care\service\Catalog::setLiveDelivery(false);
    }
    $simulated=$Db::name($deliveryTable)->where('id',$pending['id'])->find();
    if (!$simulated || $simulated['status']!=='simulated'
        || $Db::name($messageTable)->where('delivery_id',$pending['id'])->count()) {
        throw new RuntimeException('Historical simulation became a live inbox message');
    }
    $expired=$prepare($createRule($admin),4000);
    if ($expired['status']!=='missed'
        || $Db::name($deliveryTable)->where('run_id',$expired['id'])->count()) {
        throw new RuntimeException('Occurrence beyond 60-minute window was not missed');
    }
    $owned=$prepare($createRule($accounts['allowed']['jwt']),180);
    $engine->buildId((int)$owned['id']);
    $ownedDelivery=$Db::name($deliveryTable)->where('run_id',$owned['id'])->where('client_id',1)->find();
    if (!$ownedDelivery || $ownedDelivery['status']!=='pending') throw new RuntimeException('Owned test delivery not pending');
    $manageIds=[];
    foreach ($auth as $row) if ($row['name']==='addon\\six_client_care\\controller\\AdminController::create') $manageIds[(int)$row['id']]=true;
    if (!$manageIds) throw new RuntimeException('Care management auth not found');
    $remaining=array_values(array_diff(array_keys($allowed),array_keys($manageIds)));
    $ok($request('PUT',$api.'/admin/role/'.$roles['allowed'],$admin,[
        'name'=>$marker.'-allowed','description'=>'management revoked for isolated test',
        'auth'=>$remaining,'auth_widget'=>[]]),'revoke care management');
    $engine->tick(); // Native add_task path may queue; the revoked author cannot send.
    $current=$Db::name($deliveryTable)->where('id',$ownedDelivery['id'])->find();
    if ($current['status']==='pending') $engine->deliver((int)$ownedDelivery['id'],0);
    $blocked=$Db::name($deliveryTable)->where('id',$ownedDelivery['id'])->find();
    if (in_array($blocked['status'],['inbox','accepted','simulated'],true)
        || $Db::name($messageTable)->where('delivery_id',$ownedDelivery['id'])->count()) {
        throw new RuntimeException('Revoked author still caused delivery');
    }
    echo json_encode(['result'=>'pass','allowed_admin_id'=>$accounts['allowed']['id'],
        'denied_admin_id'=>$accounts['denied']['id'],'roles'=>$roles,
        'late_run_id'=>(int)$late['id'],'expired_run_id'=>(int)$expired['id'],
        'revoked_delivery_id'=>(int)$ownedDelivery['id']],JSON_THROW_ON_ERROR),"\n";
} catch(Throwable $e) {
    fwrite(STDERR,"native HTTP role check failed: ".$e->getMessage()."\n"); exit(1);
}
