<?php
/** One synthetic inbox message through the native plugin task entry, for PC/mobile UI checks. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || count($argv) !== 2) {
    fwrite(STDERR, "Usage: php tests/native_inbox_ui_fixture.php ISOLATED_ROOT\n");
    exit(2);
}
$root = realpath($argv[1]);
$base = rtrim((string) getenv('V10_TEST_BASE'), '/');
$jwt = (string) getenv('V10_TEST_ADMIN_JWT');
if ($root !== '/dev/shm/006idc-public-v10-remediation-20261210/10.7.5'
    || $base !== 'http://127.0.0.1:18995' || substr_count($jwt, '.') !== 2
    || !is_file($root.'/config.php') || !is_file($root.'/config/database.php')
    || getenv('V10_TEST_SYNTHETIC_NOTICES') !== '1') {
    fwrite(STDERR, "Refusing non-isolated UI fixture host\n");
    exit(2);
}
require $root.'/config.php';
require $root.'/vendor/autoload.php';
$native = require $root.'/config/database.php';
$db = $native['connections']['mysql'];
$dbName = (string) $db['database'];
$dbHost = (string) $db['hostname'];
$dbPort = (string) $db['hostport'];
if (!preg_match('/^v10_public_[A-Za-z0-9_]+$/D', $dbName)
    || $dbName === 'v10_public_lifecycle_single'
    || !in_array($dbHost, ['127.0.0.1', 'localhost'], true)
    || (string) getenv('V10_TEST_DB_PORT') === ''
    || $dbPort !== (string) getenv('V10_TEST_DB_PORT')) {
    fwrite(STDERR, "Refusing database outside explicit isolated port/name\n");
    exit(2);
}
$request = static function (string $method, string $path, ?array $body = null) use ($base, $jwt): array {
    $ch = curl_init($base.$path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$jwt, 'Content-Type: application/json', 'Accept: application/json']]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    $raw = curl_exec($ch); $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($json) || $http !== 200 || (int) ($json['status'] ?? 0) !== 200) {
        throw new RuntimeException('Native care API failed at '.$method.' '.$path.': HTTP '.$http.', API '.(int) ($json['status'] ?? 0));
    }
    return (array) ($json['data'] ?? []);
};
$api = '/hgeihssx/v1/six_client_care';
$mode = static function (bool $enabled) use ($request, $api): void {
    $result = $request('PUT', $api.'/mode', ['live_delivery' => $enabled]);
    if ((bool) ($result['live_delivery'] ?? !$enabled) !== $enabled) {
        throw new RuntimeException('Care delivery mode did not persist');
    }
};

$ruleId = 0;
$modeOpened = false;
$output = null;
$failure = null;
try {
    date_default_timezone_set('Asia/Shanghai');
    if (!defined('IDCSMART_ROOT')) define('IDCSMART_ROOT', $root.'/');
    if (!defined('WEB_ROOT')) define('WEB_ROOT', $root.'/public/');
    if (!defined('UPLOAD_DEFAULT')) define('UPLOAD_DEFAULT', WEB_ROOT.'upload/common/default/');
    $app = new \think\App($root); $app->initialize();
    $Db = \think\facade\Db::class;
    $Catalog = \addon\six_client_care\service\Catalog::class;
    $Engine = \addon\six_client_care\service\Engine::class;
    if (!$Catalog::enabled() || $Catalog::liveDelivery()) {
        throw new RuntimeException('Care must start enabled and in simulation mode');
    }
    $client = $Db::name('client')->where('id', 1)->field('id,status')->find();
    if (!$client || (int) $client['status'] !== 1) throw new RuntimeException('Synthetic client 1 unavailable');
    if ($Db::name('addon_six_client_care_delivery')->whereIn('status', ['pending', 'sending'])->count()) {
        throw new RuntimeException('Other care deliveries are active; refusing global mode flip');
    }
    $schedule = ['kind' => 'once', 'start_date' => date('Y-m-d', time()+86400),
        'end_date' => '', 'time' => '12:00', 'timezone' => 'Asia/Shanghai',
        'dispatch_window_minutes' => 60];
    $title = 'UI合成关怀-'.bin2hex(random_bytes(4));
    $created = $request('POST', $api.'/rules', [
        'title' => $title, 'channel' => 'inbox', 'body' => '<p>仅用于隔离站收件箱界面验收</p>',
        'granularity' => 'client', 'filters' => ['client_ids' => [1]],
        'schedule' => $schedule, 'enable' => true,
    ]);
    $ruleId = (int) ($created['id'] ?? 0);
    if ($ruleId < 1 || (int) ($created['version'] ?? 0) !== 1) throw new RuntimeException('Synthetic care rule missing');
    $rule = $Db::name('addon_six_client_care_rule')->where('id', $ruleId)->find();
    $auth = json_decode((string) ($rule['authorization'] ?? ''), true);
    if (!$rule || $rule['status'] !== 'enabled' || (int) ($auth['admin_id'] ?? 0) < 1) {
        throw new RuntimeException('Synthetic rule lacks native administrator authorization');
    }
    \addon\six_client_care\service\Authorization::context($rule);
    $modeOpened = true; $mode(true);
    if (!$Catalog::liveDelivery()) throw new RuntimeException('Care live mode not visible to Engine');
    // Only this new rule's own due time is accelerated; no global tick or add_task is called.
    $due = time()-30;
    $changed = $Db::name('addon_six_client_care_rule')->where('id', $ruleId)
        ->where('status', 'enabled')->where('version', 1)->update(['next_run_at' => $due]);
    if ($changed !== 1) throw new RuntimeException('Synthetic due time not updated');
    $engine = new class extends \addon\six_client_care\service\Engine {
        public function startAt(int $id, int $now): void { $checked = null; $this->start($id, $now, $checked); }
        public function buildId(int $id): void { $this->build($id); }
    };
    $engine->startAt($ruleId, time());
    $run = $Db::name('addon_six_client_care_run')->where('rule_id', $ruleId)->where('scheduled_at', $due)->find();
    if (!$run || $run['status'] !== 'building') throw new RuntimeException('Native Engine did not start synthetic run');
    $snapshot = json_decode((string) $run['snapshot'], true);
    if (!is_array($snapshot) || empty($snapshot['live_delivery']) || $snapshot['channel'] !== 'inbox'
        || (int) ($snapshot['authorization']['admin_id'] ?? 0) !== (int) $auth['admin_id']) {
        throw new RuntimeException('Synthetic run did not freeze authorized inbox live mode');
    }
    $engine->buildId((int) $run['id']);
    $run = $Db::name('addon_six_client_care_run')->where('id', $run['id'])->find();
    $delivery = $Db::name('addon_six_client_care_delivery')->where('run_id', $run['id'])->where('client_id', 1)->find();
    if ($run['status'] !== 'ready' || !$delivery || $delivery['status'] !== 'pending'
        || (int) $delivery['attempt'] !== 0 || (int) $delivery['host_id'] !== 0) {
        throw new RuntimeException('Native Engine did not build one pending client inbox delivery');
    }
    $plugin = new \addon\six_client_care\SixClientCare();
    $task = ['type' => $Engine::TASK_TYPE, 'task_data' => [
        'delivery_id' => (int) $delivery['id'], 'attempt' => 0,
    ]];
    if ($plugin->taskRun($task) !== 'Finish') throw new RuntimeException('Targeted task handler did not finish');
    // The same attempt must not create a second message.
    $plugin->taskRun($task);
    $delivery = $Db::name('addon_six_client_care_delivery')->where('id', $delivery['id'])->find();
    $message = $Db::name('addon_six_client_care_message')->where('delivery_id', $delivery['id'])->find();
    $count = $Db::name('addon_six_client_care_message')->where('delivery_id', $delivery['id'])->count();
    if ($delivery['status'] !== 'inbox' || !$message || (int) $message['client_id'] !== 1
        || (int) $message['read_at'] !== 0 || (int) $message['deleted_at'] !== 0 || (int) $count !== 1) {
        throw new RuntimeException('Targeted inbox task failed or duplicated');
    }
    $output = ['result' => 'pass', 'rule_id' => $ruleId, 'run_id' => (int) $run['id'],
        'delivery_id' => (int) $delivery['id'], 'message_id' => (int) $message['id'],
        'title' => $title, 'client_id' => 1, 'message_unread' => true,
        'duplicates' => 0];
} catch (Throwable $error) {
    $failure = $error;
} finally {
    if ($modeOpened) {
        try { $mode(false); }
        catch (Throwable $error) {
            try { \addon\six_client_care\service\Catalog::setLiveDelivery(false); }
            catch (Throwable $fallbackError) { if ($failure === null) $failure = $fallbackError; }
        }
    }
    if ($ruleId > 0) {
        try {
            $current = \think\facade\Db::name('addon_six_client_care_rule')->where('id', $ruleId)->find();
            if ($current && $current['status'] === 'enabled') {
                $request('PUT', $api.'/rules/'.$ruleId.'/status',
                    ['version' => (int) $current['version'], 'status' => 'paused']);
            }
        } catch (Throwable $error) { if ($failure === null) $failure = $error; }
    }
}
if ($failure === null && $modeOpened && \addon\six_client_care\service\Catalog::liveDelivery()) {
    $failure = new RuntimeException('Care mode was not restored to simulation');
}
if ($failure === null && $ruleId > 0) {
    $current = \think\facade\Db::name('addon_six_client_care_rule')->where('id', $ruleId)->find();
    if (!$current || $current['status'] !== 'paused') {
        $failure = new RuntimeException('Synthetic rule was not paused after target delivery');
    }
}
if ($failure !== null || $output === null) {
    fwrite(STDERR, "care inbox UI fixture failed: ".($failure ? $failure->getMessage() : 'No result')."\n");
    exit(1);
}
echo json_encode($output, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
