<?php
namespace app\common\model {
    // Only the read interface used for stale task reconciliation.
    final class TaskWaitModel
    {
        public function where($field,$value)
        {
            return \think\facade\Db::name('task_wait')->where($field,$value);
        }
    }
}
namespace addon\six_client_care\service {
    function time() { return $GLOBALS['clock'] ?? \time(); }
    function add_task($data)
    {
        if (!isset($GLOBALS['clock'])) return ['status'=>200];
        global $pdo,$calls;
        ++$calls;
        $row=[$data['type'],$data['rel_id'],json_encode($data['task_data'])];
        $query=$pdo->prepare("SELECT 1 FROM task_wait WHERE type=? AND rel_id=? AND task_data=? AND status IN ('Wait','Exec')");
        $query->execute($row);
        if ($query->fetchColumn()) return ['status'=>400];
        $pdo->prepare("INSERT INTO task_wait VALUES (?,?,?,'Wait')")->execute($row);
        return ['status'=>200];
    }
}
namespace {
    require __DIR__.'/queue_capacity.php';
    $pdo->exec('CREATE TABLE task_wait (type TEXT,rel_id INTEGER,task_data TEXT,status TEXT)');
    $pdo->exec('CREATE INDEX active_task ON task_wait (type,rel_id)');
    $table='addon_six_client_care_delivery';
    $pdo->exec("UPDATE $table SET status='inbox' WHERE run_id<>$bulkRun");
    $pdo->exec("UPDATE $table SET queued_at=0 WHERE run_id=$bulkRun");
    // Exercise only the existing backlog, even when the clock crosses a daily trigger.
    $pdo->exec("UPDATE addon_six_client_care_rule SET next_run_at=0");
    $start=time();
    $calls=0;
    for ($minute=6;$minute<60;++$minute) {
        $clock=$start+$minute*60;
        $engine->tick();
        $pdo->exec("UPDATE $table SET status='inbox' WHERE id IN (SELECT rel_id FROM task_wait WHERE status='Wait' ORDER BY rowid LIMIT 120)");
        $pdo->exec("UPDATE task_wait SET status='Finish' WHERE status='Wait' AND rel_id IN (SELECT id FROM $table WHERE status='inbox')");
    }
    $done=(int)$pdo->query("SELECT count(*) FROM $table WHERE run_id=$bulkRun AND status='inbox'")->fetchColumn();
    check($done===6000 && $calls===6000, "slow worker completes $done deliveries with $calls submissions");
    // A vanished task must still be recovered, even with unrelated work for the same ID.
    $ids=$pdo->query("SELECT id FROM $table WHERE run_id=$bulkRun ORDER BY id LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
    [$lost,$running,$fresh]=$ids;
    $clock=$start+3599;
    $pdo->exec("UPDATE addon_six_client_care_run SET status='ready',scheduled_at=$start WHERE id=$bulkRun");
    $pdo->exec("UPDATE $table SET status='pending',queued_at=$start WHERE id IN ($lost,$running,$fresh)");
    $pdo->exec("UPDATE $table SET queued_at=0 WHERE id=$fresh");
    $pdo->exec("UPDATE task_wait SET status='Exec' WHERE rel_id=$running");
    $pdo->exec("UPDATE task_wait SET type='foreign',status='Wait' WHERE rel_id=$lost");
    $engine->tick();
    $waiting=$pdo->query("SELECT rel_id FROM task_wait WHERE status='Wait' AND type<>'foreign' ORDER BY rowid")->fetchAll(PDO::FETCH_COLUMN);
    check($calls===6002 && $waiting===[$fresh,$lost], 'new tasks first, missing task restored, active task untouched');
}
