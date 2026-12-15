<?php
namespace addon\six_client_care;
use app\common\lib\Plugin;
use addon\six_client_care\service\Schema;
use addon\six_client_care\service\Engine;
class SixClientCare extends Plugin
{
    public $noNav = true;
    public $info = ['name'=>'SixClientCare','title'=>'用户关怀','description'=>'客户筛选、周期关怀、站内信与邮件','author'=>'006IDC','version'=>'1.0.0'];
    public function install() { Schema::install(); Schema::pauseAll(); return true; }
    public function upgrade() { Schema::install(); return true; }
    public function uninstall() { Schema::pauseAll(); return true; }
    public function minuteCron() { (new Engine())->tick(); }
    public function taskRun($data) {
        if (($data['type'] ?? '') !== Engine::TASK_TYPE) return null;
        $payload = is_array($data['task_data'] ?? null) ? $data['task_data'] : json_decode($data['task_data'] ?? '{}',true);
        (new Engine())->deliver((int)($payload['delivery_id'] ?? 0),(int)($payload['attempt'] ?? -1));
        return 'Finish';
    }
}
