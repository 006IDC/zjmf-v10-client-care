<?php
// Run the actual upgrade with a synthetic registry. Unexpected writes fail the test.
namespace app\common\lib { class Plugin {} }
namespace think\facade {
    final class Db
    {
        public static $registry;
        public static $created = [];
        public static function execute($sql, $params = [])
        {
            self::$created[] = $sql;
            if (!preg_match('/^(?:CREATE TABLE IF NOT EXISTS|INSERT IGNORE INTO)\b/i', ltrim($sql))
                || strpos($sql, 'addon_six_client_care') === false) {
                throw new \RuntimeException('Unexpected upgrade SQL');
            }
        }
    }
}
namespace {
    use think\facade\Db;
    function config($key) { return $key === 'six_client_care.live_delivery' ? false : 'test_'; }
    require __DIR__ . '/../six_client_care/service/Schema.php';
    require __DIR__ . '/../six_client_care/SixClientCare.php';

    $plugin = new \addon\six_client_care\SixClientCare();
    foreach ([0, 1] as $enabled) {
        $custom = ['custom' => 'site-specific'];
        $expected = ['id' => 7, 'name' => 'SixClientCare', 'version' => '0.4.4',
            'status' => $enabled, 'config' => json_encode($custom)];
        Db::$registry = $expected;
        for ($pass = 0; $pass < 2; $pass++) {
            if ($plugin->upgrade() !== true || Db::$registry !== $expected) {
                throw new RuntimeException('Upgrade changed status or custom settings');
            }
        }
    }
    $rules = array_filter(Db::$created, static function ($sql) {
        return strpos($sql, 'test_addon_six_client_care_rule`') !== false
            && preg_match('/authorization\x60?\s+text\s+not null/i', $sql);
    });
    if (count($rules) !== 4) throw new RuntimeException('Fresh schema must include authorization without ALTER or backfill');
    echo "PASS enabled and disabled upgrades preserve configuration\n";
}
