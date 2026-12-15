<?php
namespace addon\six_client_care\service;
use think\facade\Db;
class Catalog
{
    public static function enabled(): bool { return (int)Db::name('plugin')->where('name','SixClientCare')->where('module','addon')->value('status') === 1; }
    public static function liveDelivery(bool $lock=false): bool
    {
        $query=Db::name('addon_six_client_care_setting')->where('id',1);
        if($lock) $query->lock(true);
        return (int)$query->value('live_delivery') === 1;
    }
    public static function runLiveDelivery(int $runId, bool $lock=false): bool
    {
        $query=Db::name('addon_six_client_care_run')->where('id',$runId);
        if($lock) $query->lock(true);
        $snapshot=$query->value('snapshot');
        return !empty((json_decode((string)$snapshot,true) ?: [])['live_delivery']);
    }
    public static function setLiveDelivery(bool $enabled): bool
    {
        Db::transaction(function()use($enabled){
            self::liveDelivery(true);
            if(!$enabled) {
                // A mode change permanently freezes unsent occurrences as simulations.
                $runs=Db::name('addon_six_client_care_run')->whereIn('status',['building','ready'])->lock(true)->select()->toArray();
                foreach($runs as $run) {
                    $snapshot=json_decode($run['snapshot'],true);
                    if(empty($snapshot['live_delivery'])) continue;
                    $snapshot['live_delivery']=false;
                    Db::name('addon_six_client_care_run')->where('id',$run['id'])->update([
                        'snapshot'=>json_encode($snapshot,JSON_UNESCAPED_UNICODE)
                    ]);
                }
            }
            Db::name('addon_six_client_care_setting')->where('id',1)
                ->update(['live_delivery'=>$enabled?1:0,'updated_at'=>time()]);
        });
        return self::liveDelivery();
    }

    private static function productChoices(): array
    {
        $products=array_map(function($row){return ['id'=>(int)$row['id'],'name'=>(string)$row['name']];},
            (new \app\common\model\ProductModel())->searchProduct('')['list']);
        // Keep the editor's established ID ordering; native search uses sale order.
        usort($products,function($a,$b){return $a['id'] <=> $b['id'];});
        return $products;
    }
    public static function metadata(): array
    {
        $interfaces = ['email' => Db::name('plugin')->where('module', 'mail')->where('status', 1)
            ->field('name,title')->select()->toArray()];
        $modules=[];
        foreach(Db::name('server')->where('module','<>','')->column('module') as $m) $modules[$m]=['name'=>$m,'title'=>$m];
        foreach(Db::name('upstream_product')->where('res_module','<>','')->column('res_module') as $m) $modules[$m]=['name'=>$m,'title'=>$m];
        return ['timezone'=>date_default_timezone_get(),'live_delivery'=>self::liveDelivery(),'interfaces'=>$interfaces,'products'=>self::productChoices(),'groups'=>Db::name('product_group')->field('id,name')->order('id')->select()->toArray(),'modules'=>array_values($modules),'variables'=>['system_website_name','system_website_url','client_username','client_company','client_id','matched_product_count','product_name','product_id','host_id','product_due_time']];
    }
    public static function channel(array $rule): void
    {
        if ($rule['channel'] === 'inbox') {
            return;
        }
        if ($rule['channel'] !== 'email') {
            throw new \InvalidArgumentException('通知方式无效');
        }
        if (!Db::name('plugin')->where('module', 'mail')->where('name', $rule['interface_name'])
            ->where('status', 1)->find()) {
            throw new \InvalidArgumentException('所选邮件接口未安装或已停用');
        }
    }
    public static function refs(array $f): void
    {
        foreach(['client_ids'=>'client','product_ids'=>'product','group_ids'=>'product_group'] as $key=>$table) {
            if($f[$key] && Db::name($table)->whereIn('id',$f[$key])->count()!==count($f[$key])) throw new \InvalidArgumentException('筛选对象已失效，请重新选择'.$key);
        }
        if($f['module_names']) {
            $known=array_column(self::metadata()['modules'],'name');
            if(array_diff($f['module_names'],$known)) throw new \InvalidArgumentException('所选商品模块接口已失效');
        }
    }
    public static function recipient(array $c,array $r): string
    {
        if(!$c || (int)$c['status']!==1) return '客户不存在或已禁用';
        if($r['channel']==='inbox') return '';
        if (empty($c['receive_email']) || !client_notice(['type' => 'email', 'client_id' => (int) $c['id']])) {
            return '客户已关闭邮件通知';
        }
        return filter_var($c['email'], FILTER_VALIDATE_EMAIL) ? '' : '邮箱无效或缺失';
    }
    public static function masked(array $c,string $channel): string
    {
        if($channel==='email') { $parts=explode('@',$c['email'],2); return count($parts)===2?mb_substr($parts[0],0,1).'***@'.$parts[1]:'未设置'; }
        return '站内信';
    }
}
