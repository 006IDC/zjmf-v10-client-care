<?php
/** Two-phase old-release pending-delivery upgrade check. Isolated fixture only. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || count($argv) !== 3 || !in_array($argv[1], ['seed', 'verify'], true)) {
    fwrite(STDERR, "Usage: php tests/native_old_pending_upgrade.php seed|verify ISOLATED_ROOT\n");
    exit(2);
}
$phase = $argv[1];
$root = realpath($argv[2]);
$base = rtrim((string) getenv('V10_TEST_BASE'), '/');
$socket = (string) getenv('V10_TEST_DB_SOCKET');
if ($root !== '/dev/shm/006idc-public-v10-remediation-20261210/10.7.5'
    || $base !== 'http://127.0.0.1:18995'
    || $socket !== dirname($root).'/mysql.sock'
    || !is_file($root.'/config.php') || !is_file($root.'/config/database.php')
    || getenv('V10_TEST_SYNTHETIC_NOTICES') !== '1') {
    fwrite(STDERR, "Refusing non-isolated lifecycle host\n");
    exit(2);
}
require $root.'/config.php';
require $root.'/vendor/autoload.php';
$native = require $root.'/config/database.php';
$db = $native['connections']['mysql'];
$prefix = (string) $db['prefix'];
if ($db['database'] !== 'v10_public_lifecycle_single'
    || !preg_match('/^[A-Za-z0-9_]+$/D', $prefix)) {
    fwrite(STDERR, "Refusing non-isolated lifecycle database\n");
    exit(2);
}
$pluginRoot = $root.'/public/plugins/addon/six_client_care';
$oldPluginHash = 'e07d02c3d8ce74f8184dd7af2bf6ecf540e8cab8270caf9d562218f7ddefa24a';
$oldEngineHash = 'd6f9dff0f8db854a9fa7b404c7c3c84dc7cb10ee18d9937d403d49c52f0d92d5';
$newPluginHash = 'f1fb1b76d9b0a7a21c6060037c0043a22e039fef9867f43e4fab8fece20a90c3';
if (!is_file($pluginRoot.'/SixClientCare.php') || !is_file($pluginRoot.'/service/Engine.php')
    || hash_file('sha256', $pluginRoot.'/SixClientCare.php') !== ($phase === 'seed' ? $oldPluginHash : $newPluginHash)
    || ($phase === 'seed' && hash_file('sha256', $pluginRoot.'/service/Engine.php') !== $oldEngineHash)) {
    fwrite(STDERR, "Installed care payload does not match the selected release phase\n");
    exit(2);
}

try {
    $pdo = new PDO('mysql:unix_socket='.$socket.';dbname='.$db['database'].';charset='.$db['charset'],
        $db['username'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
    if ($pdo->query('SELECT @@socket')->fetchColumn() !== $socket
        || $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'v10_public_lifecycle_single') {
        throw new RuntimeException('Connected database identity differs');
    }
    if ($phase === 'verify') $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    $read = static function (string $sql, array $params = []) use ($pdo): array {
        $q = $pdo->prepare($sql); $q->execute($params); return $q->fetch(PDO::FETCH_ASSOC) ?: [];
    };
    $ruleTable = $prefix.'addon_six_client_care_rule';
    $runTable = $prefix.'addon_six_client_care_run';
    $deliveryTable = $prefix.'addon_six_client_care_delivery';
    $messageTable = $prefix.'addon_six_client_care_message';
    if ($phase === 'verify') {
        $ids = [];
        foreach (['RULE', 'RUN', 'DELIVERY', 'DRAFT'] as $key) {
            $value = (string) getenv('V10_TEST_CARE_'.$key.'_ID');
            if (!preg_match('/^[1-9][0-9]*$/D', $value)) throw new RuntimeException('Missing synthetic '.$key.' ID');
            $ids[$key] = (int) $value;
        }
        $snapshotSha = (string) getenv('V10_TEST_CARE_SNAPSHOT_SHA256');
        $deliverySha = (string) getenv('V10_TEST_CARE_DELIVERY_SHA256');
        if (!preg_match('/^[a-f0-9]{64}$/D', $snapshotSha)
            || !preg_match('/^[a-f0-9]{64}$/D', $deliverySha)) throw new RuntimeException('Missing old-payload content digests');
        $rule = $read('SELECT id,status,version,authorization FROM '.$ruleTable.' WHERE id=?', [$ids['RULE']]);
        $draft = $read('SELECT id,status FROM '.$ruleTable.' WHERE id=?', [$ids['DRAFT']]);
        $run = $read('SELECT id,rule_id,rule_version,status,snapshot FROM '.$runTable.' WHERE id=?', [$ids['RUN']]);
        $delivery = $read('SELECT id,run_id,rule_id,client_id,status,attempt,queued_at,title,body,template_vars FROM '.$deliveryTable.' WHERE id=?', [$ids['DELIVERY']]);
        $message = $read('SELECT COUNT(*) n FROM '.$messageTable.' WHERE delivery_id=?', [$ids['DELIVERY']]);
        $snapshot = json_decode((string) ($run['snapshot'] ?? ''), true);
        $auth = json_decode((string) ($rule['authorization'] ?? ''), true);
        $contentSha = hash('sha256', json_encode([
            $delivery['title'] ?? null, $delivery['body'] ?? null, $delivery['template_vars'] ?? null,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if (!$rule || !in_array($rule['status'], ['enabled', 'ended'], true) || (int) $rule['version'] !== 1
            || (int) ($auth['admin_id'] ?? 0) !== 1 || ($draft['status'] ?? '') !== 'draft'
            || (int) ($run['rule_id'] ?? 0) !== $ids['RULE'] || (int) ($run['rule_version'] ?? 0) !== 1
            || ($run['status'] ?? '') !== 'ready' || hash('sha256', (string) $run['snapshot']) !== $snapshotSha
            || !is_array($snapshot) || !empty($snapshot['live_delivery'])
            || (int) ($delivery['run_id'] ?? 0) !== $ids['RUN']
            || (int) ($delivery['rule_id'] ?? 0) !== $ids['RULE']
            || (int) ($delivery['client_id'] ?? 0) !== 1
            || ($delivery['status'] ?? '') !== 'pending' || (int) ($delivery['attempt'] ?? -1) !== 0
            || (int) ($delivery['queued_at'] ?? -1) !== 0 || $contentSha !== $deliverySha
            || (int) ($message['n'] ?? -1) !== 0) {
            throw new RuntimeException('Old generated pending work was changed during native upgrade');
        }
        echo json_encode(['result' => 'pass', 'phase' => 'verify', 'rule_id' => $ids['RULE'],
            'run_id' => $ids['RUN'], 'delivery_id' => $ids['DELIVERY'],
            'draft_id' => $ids['DRAFT'], 'pending' => 1, 'ready' => 1,
            'simulated_snapshot' => true, 'inbox_messages' => 0], JSON_THROW_ON_ERROR), "\n";
        exit(0);
    }

    $jwt = (string) getenv('V10_TEST_ADMIN_JWT');
    if (substr_count($jwt, '.') !== 2) throw new RuntimeException('Isolated administrator JWT required');
    $request = static function (array $body) use ($base, $jwt): array {
        $ch = curl_init($base.'/hgeihssx/v1/six_client_care/rules');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$jwt, 'Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR)]);
        $raw = curl_exec($ch); $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        if ($http !== 200 || !is_array($json) || (int) ($json['status'] ?? 0) !== 200) {
            throw new RuntimeException('Old native rule create failed: HTTP '.$http.', API '.(int) ($json['status'] ?? 0));
        }
        return (array) ($json['data'] ?? []);
    };
    date_default_timezone_set('Asia/Shanghai');
    if (!defined('IDCSMART_ROOT')) define('IDCSMART_ROOT', $root.'/');
    if (!defined('WEB_ROOT')) define('WEB_ROOT', $root.'/public/');
    if (!defined('UPLOAD_DEFAULT')) define('UPLOAD_DEFAULT', WEB_ROOT.'upload/common/default/');
    $app = new \think\App($root); $app->initialize();
    if (!\addon\six_client_care\service\Catalog::enabled()
        || \addon\six_client_care\service\Catalog::liveDelivery()) {
        throw new RuntimeException('Old plugin must be enabled in simulation mode');
    }
    $schedule = ['kind' => 'once', 'start_date' => date('Y-m-d', time()+86400),
        'end_date' => '', 'time' => '12:00', 'timezone' => 'Asia/Shanghai',
        'dispatch_window_minutes' => 60];
    $body = ['title' => 'isolated-old-pending-'.bin2hex(random_bytes(4)),
        'channel' => 'inbox', 'body' => '<p>Isolated old release pending test</p>',
        'granularity' => 'client', 'filters' => ['client_ids' => [1]],
        'schedule' => $schedule, 'enable' => true];
    $created = $request($body);
    $ruleId = (int) ($created['id'] ?? 0);
    $body['title'] = 'isolated-old-draft-'.bin2hex(random_bytes(4));
    $body['enable'] = false;
    $draftId = (int) ($request($body)['id'] ?? 0);
    if ($ruleId < 1 || $draftId < 1) throw new RuntimeException('Old native rule IDs missing');
    $rule = $read('SELECT id,status,version,next_run_at,authorization FROM '.$ruleTable.' WHERE id=?', [$ruleId]);
    $auth = json_decode((string) ($rule['authorization'] ?? ''), true);
    $draft = $read('SELECT status FROM '.$ruleTable.' WHERE id=?', [$draftId]);
    if (($rule['status'] ?? '') !== 'enabled' || (int) ($rule['next_run_at'] ?? 0) <= time()
        || (int) ($auth['admin_id'] ?? 0) !== 1 || ($draft['status'] ?? '') !== 'draft') {
        throw new RuntimeException('Old native rule state or author differs');
    }
    // Only the old plugin's own due timestamp is accelerated; old Engine builds the actual run and delivery.
    $due = time()-30;
    $q = $pdo->prepare('UPDATE '.$ruleTable.' SET next_run_at=? WHERE id=? AND status=? AND version=?');
    $q->execute([$due, $ruleId, 'enabled', 1]);
    if ($q->rowCount() !== 1) throw new RuntimeException('Could not accelerate synthetic old occurrence');
    $engine = new class extends \addon\six_client_care\service\Engine {
        public function startAt(int $id, int $now): void { $checked = null; $this->start($id, $now, $checked); }
        public function buildId(int $id): void { $this->build($id); }
    };
    $engine->startAt($ruleId, time());
    $run = $read('SELECT id,rule_id,rule_version,status,snapshot FROM '.$runTable.' WHERE rule_id=? AND scheduled_at=?', [$ruleId, $due]);
    if (($run['status'] ?? '') !== 'building') throw new RuntimeException('Old Engine did not start a due occurrence');
    $engine->buildId((int) $run['id']);
    $run = $read('SELECT id,rule_id,rule_version,status,snapshot FROM '.$runTable.' WHERE id=?', [$run['id']]);
    $delivery = $read('SELECT id,run_id,rule_id,client_id,status,attempt,queued_at,title,body,template_vars FROM '.$deliveryTable.' WHERE run_id=? AND client_id=?', [$run['id'], 1]);
    $snapshot = json_decode((string) ($run['snapshot'] ?? ''), true);
    $message = $read('SELECT COUNT(*) n FROM '.$messageTable.' WHERE delivery_id=?', [(int) ($delivery['id'] ?? 0)]);
    if (($run['status'] ?? '') !== 'ready' || ($delivery['status'] ?? '') !== 'pending'
        || (int) ($delivery['attempt'] ?? -1) !== 0 || (int) ($delivery['queued_at'] ?? -1) !== 0
        || !is_array($snapshot) || !empty($snapshot['live_delivery'])
        || (int) ($message['n'] ?? -1) !== 0) {
        throw new RuntimeException('Old Engine did not produce unsent simulated pending work');
    }
    $deliverySha = hash('sha256', json_encode([
        $delivery['title'], $delivery['body'], $delivery['template_vars'],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    echo json_encode(['result' => 'pass', 'phase' => 'seed', 'rule_id' => $ruleId,
        'run_id' => (int) $run['id'], 'delivery_id' => (int) $delivery['id'],
        'draft_id' => $draftId, 'snapshot_sha256' => hash('sha256', (string) $run['snapshot']),
        'delivery_sha256' => $deliverySha, 'pending' => 1, 'ready' => 1,
        'simulated_snapshot' => true, 'inbox_messages' => 0], JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $error) {
    fwrite(STDERR, "old pending upgrade check failed: ".$error->getMessage()."\n");
    exit(1);
}
