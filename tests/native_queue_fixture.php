<?php
/** Prepare/assert one synthetic inbox delivery through the native global task worker. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !in_array(count($argv), [3, 4], true)
    || !in_array($argv[1] ?? '', ['setup', 'assert'], true)
    || ($argv[1] === 'setup' && count($argv) !== 3)
    || ($argv[1] === 'assert' && count($argv) !== 4)) {
    fwrite(STDERR, "Usage: php tests/native_queue_fixture.php setup|assert ISOLATED_ROOT [TASK_WAIT_ID]\n");
    exit(2);
}
$phase = $argv[1];
$receipt = [];
if ($phase === 'assert') {
    foreach (['parent' => 'V10_CARE_PARENT_TASK_ID', 'delivery' => 'V10_CARE_DELIVERY_ID',
        'run' => 'V10_CARE_RUN_ID', 'rule' => 'V10_CARE_RULE_ID'] as $name => $envName) {
        $id = filter_var(getenv($envName), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) { fwrite(STDERR, "Explicit isolated Care receipt IDs required\n"); exit(2); }
        $receipt[$name] = $id;
    }
}
$root = realpath($argv[2]);
$base = rtrim((string) getenv('V10_TEST_BASE'), '/');
$jwt = (string) getenv('V10_TEST_ADMIN_JWT');
if ($root !== '/dev/shm/006idc-public-v10-remediation-20261210/10.7.5'
    || $base !== 'http://127.0.0.1:18995' || substr_count($jwt, '.') !== 2
    || getenv('V10_TEST_SYNTHETIC_NOTICES') !== '1'
    || !is_file($root.'/config.php') || !is_file($root.'/config/database.php')
    || !is_file($root.'/vendor/autoload.php')) {
    fwrite(STDERR, "Refusing non-isolated Care queue fixture\n"); exit(2);
}
require $root.'/config.php';
require $root.'/vendor/autoload.php';
$native = require $root.'/config/database.php';
$db = $native['connections']['mysql'];
$dbName = (string) $db['database'];
if (!preg_match('/^v10_public_lifecycle_care_[A-Za-z0-9_]+$/D', $dbName)
    || !in_array((string) $db['hostname'], ['127.0.0.1', 'localhost'], true)
    || (string) $db['hostport'] !== '18996'
    || (string) getenv('V10_TEST_DB_PORT') !== '18996') {
    fwrite(STDERR, "Refusing database outside new isolated Care lifecycle profile\n"); exit(2);
}
$request = static function (string $method, string $path, ?array $body = null) use ($base, $jwt): array {
    $ch = curl_init($base.$path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$jwt, 'Content-Type: application/json', 'Accept: application/json']]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    $raw = curl_exec($ch); $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    if ($http !== 200 || !is_array($json) || (int) ($json['status'] ?? 0) !== 200) {
        throw new RuntimeException('Native Care API failed: HTTP '.$http.', API '.(int) ($json['status'] ?? 0));
    }
    return (array) ($json['data'] ?? []);
};
$api = '/hgeihssx/v1/six_client_care';
$mode = static function (bool $live) use ($request, $api): void {
    $result = $request('PUT', $api.'/mode', ['live_delivery' => $live]);
    if ((bool) ($result['live_delivery'] ?? !$live) !== $live) throw new RuntimeException('Care mode did not persist');
};

$ruleId = 0; $modeOpened = false;
try {
    date_default_timezone_set('Asia/Shanghai');
    if (!defined('IDCSMART_ROOT')) define('IDCSMART_ROOT', $root.'/');
    if (!defined('WEB_ROOT')) define('WEB_ROOT', $root.'/public/');
    if (!defined('UPLOAD_DEFAULT')) define('UPLOAD_DEFAULT', WEB_ROOT.'upload/common/default/');
    $app = new \think\App($root); $app->initialize();
    $Db = \think\facade\Db::class;
    $Catalog = \addon\six_client_care\service\Catalog::class;
    $Engine = \addon\six_client_care\service\Engine::class;
    if (!$Catalog::enabled()) throw new RuntimeException('Care plugin not enabled');

    if ($phase === 'setup') {
        // The worker has no single-ID option; this fresh profile must expose only our own Wait row.
        if ($Catalog::liveDelivery() || (int) $Db::name('task_wait')->where('status', 'Wait')->count() !== 0
            || (int) $Db::name('addon_six_client_care_rule')->count() !== 0
            || (int) $Db::name('addon_six_client_care_run')->count() !== 0
            || (int) $Db::name('addon_six_client_care_delivery')->count() !== 0) {
            throw new RuntimeException('Profile is not a fresh empty Care queue; refusing global worker fixture');
        }
        $client = $Db::name('client')->where('id', 1)->field('id,status')->find();
        if (!$client || (int) $client['status'] !== 1) throw new RuntimeException('Synthetic client 1 unavailable');
        $schedule = ['kind' => 'once', 'start_date' => date('Y-m-d', time()+86400),
            'end_date' => '', 'time' => '12:00', 'timezone' => 'Asia/Shanghai',
            'dispatch_window_minutes' => 60];
        $created = $request('POST', $api.'/rules', [
            'title' => '原生队列合成站内信-'.bin2hex(random_bytes(4)),
            'channel' => 'inbox', 'body' => '<p>仅用于隔离队列验收</p>',
            'granularity' => 'client', 'filters' => ['client_ids' => [1]],
            'schedule' => $schedule, 'enable' => true,
        ]);
        $ruleId = (int) ($created['id'] ?? 0);
        if ($ruleId < 1 || (int) ($created['version'] ?? 0) !== 1) throw new RuntimeException('Synthetic rule missing');
        $rule = $Db::name('addon_six_client_care_rule')->where('id', $ruleId)->find();
        $auth = json_decode((string) ($rule['authorization'] ?? ''), true);
        if (!$rule || $rule['status'] !== 'enabled' || (int) ($auth['admin_id'] ?? 0) < 1) {
            throw new RuntimeException('Native administrator authorization missing');
        }
        \addon\six_client_care\service\Authorization::context($rule);
        $modeOpened = true; $mode(true);
        if (!$Catalog::liveDelivery()) throw new RuntimeException('Live inbox mode not visible to Engine');
        $due = time()-30;
        if ((int) $Db::name('addon_six_client_care_rule')->where('id', $ruleId)
            ->where('version', 1)->where('status', 'enabled')->update(['next_run_at' => $due]) !== 1) {
            throw new RuntimeException('Synthetic due time not updated');
        }
        (new \addon\six_client_care\service\Engine())->tick();
        $run = $Db::name('addon_six_client_care_run')->where('rule_id', $ruleId)->find();
        $delivery = $run ? $Db::name('addon_six_client_care_delivery')->where('run_id', $run['id'])->find() : null;
        $waits = $Db::name('task_wait')->where('status', 'Wait')->select()->toArray();
        if (!$run || $run['status'] !== 'ready' || !$delivery || $delivery['status'] !== 'pending'
            || (int) $delivery['client_id'] !== 1 || (int) $delivery['attempt'] !== 0
            || count($waits) !== 1 || $waits[0]['type'] !== $Engine::TASK_TYPE
            || (int) $waits[0]['rel_id'] !== (int) $delivery['id']) {
            throw new RuntimeException('Engine did not create exactly one own-client inbox Wait task');
        }
        $payload = json_decode((string) $waits[0]['task_data'], true);
        $snapshot = json_decode((string) $run['snapshot'], true);
        if (!is_array($payload) || (int) ($payload['delivery_id'] ?? 0) !== (int) $delivery['id']
            || (int) ($payload['attempt'] ?? -1) !== 0
            || !is_array($snapshot) || empty($snapshot['live_delivery']) || $snapshot['channel'] !== 'inbox'
            || (int) ($snapshot['authorization']['admin_id'] ?? 0) !== (int) $auth['admin_id']
            || (int) $Db::name('addon_six_client_care_message')->count() !== 0) {
            throw new RuntimeException('Queued task does not match frozen synthetic inbox occurrence');
        }
        $parent = $Db::name('task')->where('id', $waits[0]['task_id'])->find();
        if (!$parent || $parent['status'] !== 'Wait' || $parent['type'] !== $Engine::TASK_TYPE
            || (int) $parent['rel_id'] !== (int) $delivery['id']) {
            throw new RuntimeException('Native parent task did not match sole inbox queue row');
        }
        echo json_encode(['phase' => 'setup', 'result' => 'pass', 'only_wait_id' => (int) $waits[0]['id'],
            'parent_task_id' => (int) $parent['id'], 'rule_id' => $ruleId,
            'run_id' => (int) $run['id'], 'delivery_id' => (int) $delivery['id'],
            'channel' => 'inbox', 'worker_safe_wait_count' => 1], JSON_THROW_ON_ERROR), "\n";
        exit(0);
    }

    $modeOpened = $Catalog::liveDelivery();
    if (!$modeOpened) throw new RuntimeException('Queued live inbox mode was not retained for native worker');
    $waitId = filter_var($argv[3], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($waitId === false) throw new RuntimeException('Valid own task_wait ID required');
    $wait = $Db::name('task_wait')->where('id', $waitId)->find();
    $parent = $Db::name('task')->where('id', $receipt['parent'])->find();
    $delivery = $Db::name('addon_six_client_care_delivery')->where('id', $receipt['delivery'])->find();
    $ruleId = $receipt['rule'];
    $rule = $Db::name('addon_six_client_care_rule')->where('id', $ruleId)->find();
    $run = $Db::name('addon_six_client_care_run')->where('id', $receipt['run'])->find();
    $message = $Db::name('addon_six_client_care_message')->where('delivery_id', $receipt['delivery'])->find();
    $parentPayload = $parent ? json_decode((string) $parent['task_data'], true) : null;
    $snapshot = $run ? json_decode((string) $run['snapshot'], true) : null;
    $authorization = $rule ? json_decode((string) $rule['authorization'], true) : null;
    if (($wait && ($wait['status'] !== 'Finish' || $wait['type'] !== $Engine::TASK_TYPE
            || (int) $wait['task_id'] !== $receipt['parent'] || (int) $wait['rel_id'] !== $receipt['delivery']))
        || !$parent || $parent['status'] !== 'Finish' || $parent['type'] !== $Engine::TASK_TYPE
        || (int) $parent['rel_id'] !== $receipt['delivery']
        || !is_array($parentPayload) || (int) ($parentPayload['delivery_id'] ?? 0) !== $receipt['delivery']
        || (int) ($parentPayload['attempt'] ?? -1) !== 0
        || !$delivery || $delivery['status'] !== 'inbox' || (int) $delivery['client_id'] !== 1
        || (int) $delivery['rule_id'] !== $ruleId || (int) $delivery['run_id'] !== $receipt['run']
        || !$rule || !is_array($authorization) || (int) ($authorization['admin_id'] ?? 0) < 1
        || !$run || $run['status'] !== 'done' || (int) $run['rule_id'] !== $ruleId
        || !is_array($snapshot) || empty($snapshot['live_delivery']) || ($snapshot['channel'] ?? '') !== 'inbox'
        || (int) ($snapshot['authorization']['admin_id'] ?? 0) !== (int) $authorization['admin_id']
        || !$message || (int) $message['client_id'] !== 1
        || (int) $Db::name('addon_six_client_care_message')->where('delivery_id', $receipt['delivery'])->count() !== 1
        || (int) $Db::name('task_wait')->where('status', 'Wait')->count() !== 0) {
        throw new RuntimeException('Native worker queue terminal state or inbox message differs');
    }
    $mode(false); $modeOpened = false;
    $rule = $Db::name('addon_six_client_care_rule')->where('id', $ruleId)->find();
    if ($rule && $rule['status'] === 'enabled') {
        $request('PUT', $api.'/rules/'.$ruleId.'/status',
            ['version' => (int) $rule['version'], 'status' => 'paused']);
    }
    echo json_encode(['phase' => 'assert', 'result' => 'pass', 'task_wait_id' => $waitId,
        'task_wait_cleaned' => !$wait, 'parent_task_id' => $receipt['parent'],
        'delivery_id' => (int) $delivery['id'],
        'message_id' => (int) $message['id'], 'only_inbox_message' => true,
        'worker_wait_remaining' => 0, 'simulation_restored' => true], JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $error) {
    if ($modeOpened) {
        try { $mode(false); } catch (Throwable $ignored) { /* Report the original queue failure. */ }
    }
    if ($ruleId > 0) {
        try {
            $rule = \think\facade\Db::name('addon_six_client_care_rule')->where('id', $ruleId)->find();
            if ($rule && $rule['status'] === 'enabled') {
                $request('PUT', $api.'/rules/'.$ruleId.'/status',
                    ['version' => (int) $rule['version'], 'status' => 'paused']);
            }
        } catch (Throwable $ignored) { /* Leave the failure visible. */ }
    }
    fwrite(STDERR, 'Care native queue fixture failed: '.$error->getMessage()."\n");
    exit(1);
}
