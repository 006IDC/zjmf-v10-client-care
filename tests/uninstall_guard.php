<?php
// Execute the real lifecycle method on an in-memory synthetic SQLite adapter.
require __DIR__.'/support/MemoryDb.php';
require __DIR__.'/../six_client_care/service/Schema.php';
use think\facade\Db;
use addon\six_client_care\service\Schema;
Db::$pdo=new PDO('sqlite::memory:'); Db::$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
Db::$pdo->exec('CREATE TABLE addon_six_client_care_rule (id INTEGER PRIMARY KEY,status TEXT,deleted_at INTEGER,next_run_at INTEGER,updated_at INTEGER)');
Db::$pdo->exec('CREATE TABLE addon_six_client_care_delivery (id INTEGER PRIMARY KEY,status TEXT,reason TEXT,finished_at INTEGER)');
Db::$pdo->exec('CREATE TABLE addon_six_client_care_run (id INTEGER PRIMARY KEY,status TEXT,finished_at INTEGER)');
Db::$pdo->exec("INSERT INTO addon_six_client_care_rule VALUES (1,'enabled',0,123,0)");
Db::$pdo->exec("INSERT INTO addon_six_client_care_delivery VALUES (1,'sending','',0),(2,'pending','',0),(3,'inbox','',1)");
Db::$pdo->exec("INSERT INTO addon_six_client_care_run VALUES (1,'ready',0),(2,'building',0),(3,'done',1)");
$before=Db::$pdo->query('SELECT * FROM addon_six_client_care_rule')->fetchAll(PDO::FETCH_ASSOC);
$refused=false;try{Schema::pauseAll();}catch(RuntimeException $e){$refused=true;}
if(!$refused||Db::$pdo->query('SELECT * FROM addon_six_client_care_rule')->fetchAll(PDO::FETCH_ASSOC)!==$before)throw new RuntimeException('Sending must refuse before changing rules');
if(Db::$pdo->query('SELECT status FROM addon_six_client_care_delivery WHERE id=2')->fetchColumn()!=='pending')throw new RuntimeException('Refused uninstall changed pending work');
Db::$pdo->exec("UPDATE addon_six_client_care_delivery SET status='sent' WHERE id=1");
Schema::pauseAll();Schema::pauseAll();
if(Db::$pdo->query('SELECT status FROM addon_six_client_care_rule WHERE id=1')->fetchColumn()!=='paused')throw new RuntimeException('Rule was not paused');
if(Db::$pdo->query('SELECT status FROM addon_six_client_care_delivery WHERE id=2')->fetchColumn()!=='cancelled')throw new RuntimeException('Pending delivery was not cancelled');
if(Db::$pdo->query('SELECT status FROM addon_six_client_care_delivery WHERE id=3')->fetchColumn()!=='inbox')throw new RuntimeException('Delivered message changed');
if(Db::$pdo->query("SELECT COUNT(*) FROM addon_six_client_care_run WHERE id IN (1,2) AND status='cancelled'")->fetchColumn()!=2)throw new RuntimeException('Ready/building work was not cancelled');
if(Db::$pdo->query('SELECT status FROM addon_six_client_care_run WHERE id=3')->fetchColumn()!=='done')throw new RuntimeException('Completed run changed');
echo "PASS sending refusal, zero partial mutations, ready/building drain, delivery history and idempotent uninstall; SQLite does not verify MySQL row-lock concurrency\n";
