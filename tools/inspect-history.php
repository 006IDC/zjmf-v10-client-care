<?php
/** Read-only care upgrade check; prints state counts and internal IDs, never message content. */
declare(strict_types=1);
if (PHP_SAPI!=='cli' || count($argv)!==2) { fwrite(STDERR,"Usage: php tools/inspect-history.php /absolute/path/to/v10\n"); exit(2); }
$root=realpath($argv[1]);
if (!$root || !is_file($root.'/vendor/autoload.php') || !is_file($root.'/config.php') || !is_file($root.'/config/database.php')) { fwrite(STDERR,"V10 root with vendor and native database config required\n"); exit(2); }
require $root.'/config.php';
require $root.'/vendor/autoload.php';
try {
    $native=require $root.'/config/database.php';
    $connection=$native['connections']['mysql'];
    $prefix=(string)$connection['prefix'];
    if (!preg_match('/^[A-Za-z0-9_]*$/D',$prefix)) throw new RuntimeException('Invalid table prefix');
    $dsn='mysql:host='.$connection['hostname'].';port='.$connection['hostport'].';dbname='.$connection['database'].';charset='.$connection['charset'];
    $pdo=new PDO($dsn,$connection['username'],$connection['password'],[PDO::ATTR_TIMEOUT=>5]);
    $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $pdo->exec('SET TRANSACTION READ ONLY'); $pdo->beginTransaction();
    $names=$pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
    $has=static function(string $suffix) use($names,$prefix):bool { return in_array($prefix.$suffix,$names,true); };
    $table=static function(string $suffix) use($prefix):string { return '`'.$prefix.$suffix.'`'; };
    $base='addon_six_client_care_'; $out=['tables'=>[],'rules'=>[],'runs'=>[],'deliveries'=>[],'run_modes'=>[],'inactive_scheduled_rule_count'=>0,'inactive_scheduled_rule_ids'=>[]];
    foreach (['rule','run','delivery','message','setting'] as $suffix) $out['tables'][$suffix]=$has($base.$suffix) ? (int)$pdo->query('SELECT COUNT(*) FROM '.$table($base.$suffix))->fetchColumn() : null;
    if ($has($base.'rule')) {
        $columns=$pdo->query('SHOW COLUMNS FROM '.$table($base.'rule'))->fetchAll(PDO::FETCH_COLUMN);
        $auth=in_array('authorization',$columns,true);
        $query='SELECT id,status,next_run_at,deleted_at'.($auth?',authorization':'').' FROM '.$table($base.'rule').' ORDER BY id';
        foreach ($pdo->query($query,PDO::FETCH_ASSOC) as $r) {
            $key=$r['status'].((int)$r['deleted_at']>0?':deleted':':current').($auth && ($r['authorization']===null || $r['authorization']==='')?':missing_authorization':'');
            if (!isset($out['rules'][$key])) $out['rules'][$key]=['count'=>0,'ids'=>[]];
            ++$out['rules'][$key]['count'];
            if (count($out['rules'][$key]['ids'])<100) $out['rules'][$key]['ids'][]=(int)$r['id'];
            if ((int)$r['next_run_at']>0 && $r['status']!=='enabled') {
                ++$out['inactive_scheduled_rule_count'];
                if (count($out['inactive_scheduled_rule_ids']??[])<100) $out['inactive_scheduled_rule_ids'][]=(int)$r['id'];
            }
        }
    }
    if ($has($base.'run')) {
        foreach ($pdo->query('SELECT id,status,snapshot FROM '.$table($base.'run').' ORDER BY id',PDO::FETCH_ASSOC) as $r) {
            $key=$r['status']; if (!isset($out['runs'][$key])) $out['runs'][$key]=['count'=>0,'ids'=>[]];
            ++$out['runs'][$key]['count'];
            if (count($out['runs'][$key]['ids'])<100) $out['runs'][$key]['ids'][]=(int)$r['id'];
            $snapshot=json_decode((string)$r['snapshot'],true);
            $mode=!is_array($snapshot)?'unknown':(empty($snapshot['live_delivery'])?'simulation':'live');
            $modeKey=$mode.':'.$key;
            if (!isset($out['run_modes'][$modeKey])) $out['run_modes'][$modeKey]=['count'=>0,'ids'=>[]];
            ++$out['run_modes'][$modeKey]['count'];
            if (count($out['run_modes'][$modeKey]['ids'])<100) $out['run_modes'][$modeKey]['ids'][]=(int)$r['id'];
        }
    }
    if ($has($base.'delivery')) {
        foreach ($pdo->query('SELECT id,status FROM '.$table($base.'delivery').' ORDER BY id',PDO::FETCH_ASSOC) as $r) {
            $key=$r['status']; if (!isset($out['deliveries'][$key])) $out['deliveries'][$key]=['count'=>0,'ids'=>[]];
            ++$out['deliveries'][$key]['count'];
            if (count($out['deliveries'][$key]['ids'])<100) $out['deliveries'][$key]['ids'][]=(int)$r['id'];
        }
    }
    if ($has($base.'setting')) $out['live_delivery_setting']=$pdo->query('SELECT live_delivery FROM '.$table($base.'setting').' WHERE id=1')->fetchColumn();
    $pdo->rollBack(); echo json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),"\n";
} catch(Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR,"Read-only inspection failed: ".get_class($e)."\n"); exit(1);
}
