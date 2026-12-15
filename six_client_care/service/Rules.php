<?php
namespace addon\six_client_care\service;
use think\facade\Db;
class Rules
{
    public static function decode(array $row): array
    {
        foreach(['filters','schedule','authorization'] as $key) if(isset($row[$key]) && is_string($row[$key])) $row[$key]=json_decode($row[$key],true);
        foreach(['id','version','next_run_at'] as $key) if(isset($row[$key])) $row[$key]=(int)$row[$key];
        return $row;
    }
    public static function get(int $id): array
    {
        $r=Db::name('addon_six_client_care_rule')->where('id',$id)->where('deleted_at',0)->find();
        if(!$r) throw new \InvalidArgumentException('推送规则不存在');
        return self::decode($r);
    }
    public static function normalize(array $p,bool $captureAuthorization=true): array
    {
        foreach(['title','channel','body','granularity'] as $key) if(!isset($p[$key]) || !is_string($p[$key])) throw new \InvalidArgumentException('请填写标题、渠道、内容及发送粒度');
        if(!is_array($p['schedule']??null)||!is_array($p['filters']??null)) throw new \InvalidArgumentException('请配置推送时间与目标');
        $r=['authorization'=>$captureAuthorization?Authorization::capture():[],'title'=>trim($p['title']),'channel'=>$p['channel'],'body'=>$p['body'],'granularity'=>$p['granularity'],'interface_name'=>(string)($p['interface_name']??''),'schedule'=>Schedule::normalize($p['schedule']),'filters'=>Audience::normalize($p['filters'])];
        Catalog::channel($r);
        if ($r['channel']==='inbox') $r['interface_name']='';
        Content::validate($r['title'],$r['body'],$r['channel'],$r['granularity']);
        $r['body']=Content::sanitize($r['body']);
        Catalog::refs($r['filters']);
        return $r;
    }
    public static function save(array $p,?int $id=null): array
    {
        $r=self::normalize($p);Authorization::context($r);$now=time();
        $enable=$p['enable']??false;
        if(!in_array($enable,[true,false,0,1,'0','1'],true)) throw new \InvalidArgumentException('启用状态无效');
        $next=$enable?Schedule::next($r['schedule'],$now):null;
        if($enable && !$next) throw new \InvalidArgumentException('有效日期内没有未来执行时间，请重新配置');
        return Db::transaction(function()use($r,$p,$id,$now,$enable,$next){
            $write=$r;foreach(['schedule','filters','authorization'] as $key) $write[$key]=json_encode($write[$key],JSON_UNESCAPED_UNICODE);
            $write+=['status'=>$enable?'enabled':'draft','next_run_at'=>$next?:0,'last_error'=>'','updated_at'=>$now];
            if($id) {
                $old=Db::name('addon_six_client_care_rule')->where('id',$id)->where('deleted_at',0)->lock(true)->find();
                if(!$old || (int)($p['version']??0)!==(int)$old['version']) throw new \InvalidArgumentException('规则已被修改，请刷新后重试');
                $write['version']=(int)$old['version']+1;
                if(!$enable) $write['status']='paused';
                self::cancel($id,'规则已更新');
                Db::name('addon_six_client_care_rule')->where('id',$id)->update($write);
            } else { $write+=['version'=>1,'created_at'=>$now];$id=Db::name('addon_six_client_care_rule')->insertGetId($write); }
            return self::get((int)$id);
        });
    }
    public static function change(int $id,int $version,string $status): array
    {
        if(!in_array($status,['enabled','paused','deleted'],true)) throw new \InvalidArgumentException('规则状态无效');
        return Db::transaction(function()use($id,$version,$status){
            $old=Db::name('addon_six_client_care_rule')->where('id',$id)->where('deleted_at',0)->lock(true)->find();
            if(!$old || (int)$old['version']!==$version) throw new \InvalidArgumentException('规则已被修改，请刷新后重试');
            $r=self::decode($old);$next=0;
            if($status==='enabled') {
                Authorization::context($r);
                Catalog::channel($r);Catalog::refs($r['filters']);
                $next=Schedule::next($r['schedule'],time());
                if(!$next) throw new \InvalidArgumentException('有效日期内没有未来执行时间');
            }
            self::cancel($id,'规则已'.$status);
            Db::name('addon_six_client_care_rule')->where('id',$id)->update(['status'=>$status==='deleted'?'paused':$status,'version'=>$version+1,'next_run_at'=>$next?:0,'deleted_at'=>$status==='deleted'?time():0,'updated_at'=>time(),'last_error'=>'']);
            return $status==='deleted'?['id'=>$id]:self::get($id);
        });
    }
    public static function cancel(int $id,string $reason): void
    {
        Db::name('addon_six_client_care_delivery')->where('rule_id',$id)->where('status','pending')->update(['status'=>'cancelled','reason'=>$reason,'finished_at'=>time()]);
        Db::name('addon_six_client_care_run')->where('rule_id',$id)->where('status','building')->update(['status'=>'cancelled','reason'=>$reason,'finished_at'=>time()]);
    }
    public static function preview(array $p): array
    {
        $r=self::normalize($p,false);$page=max(1,(int)($p['page']??1));$limit=max(1,min(100,(int)($p['limit']??20)));$start=($page-1)*$limit;
        $max=(int)Db::name('client')->max('id');$cursor=0;$clients=0;$messages=0;$eligible=0;$list=[];$sampleClient=null;$sampleHost=0;$now=time();$began=microtime(true);
        do {
            $batch=Audience::clientPage($r,$cursor,$max,$now);
            foreach($batch as $c) {
                $cursor=(int)$c['id'];$rows=Audience::rows($r,$c,false);
                if($rows) ++$clients;
                foreach($rows as $row) {
                    if($row['eligible']) ++$eligible;
                    if(!$sampleClient || ((int)($p['sample_client_id']??0)===$row['client_id'] && (empty($p['sample_host_id']) || (int)$p['sample_host_id']===$row['host_id']))) {$sampleClient=$c;$sampleHost=$row['host_id'];}
                    if($messages>=$start && count($list)<$limit) { $brief=$row;unset($brief['body'],$brief['title'],$brief['template_vars']);$list[]=$brief; }
                    ++$messages;
                }
            }
            if(microtime(true)-$began>12) throw new \InvalidArgumentException('名单计算超过本次预览时限，请缩小筛选范围后重试');
        }while(count($batch)===100);
        $sample=null;
        if($sampleClient) foreach(Audience::rows($r,$sampleClient) as $row) if($row['host_id']===$sampleHost) {$sample=$row;break;}
        if(!$sample){$vars=['system_website_name'=>(string)configuration('website_name'),'system_website_url'=>(string)configuration('website_url'),'client_username'=>'示例客户','client_company'=>'示例公司','client_id'=>0,'matched_product_count'=>0,'product_name'=>'示例产品','product_id'=>0,'host_id'=>0,'product_due_time'=>'示例到期时间'];$sample=['title'=>Content::render($r['title'],$vars,false),'body'=>Content::render($r['body'],$vars)];}
        return ['total_clients'=>$clients,'total_messages'=>$messages,'eligible_messages'=>$eligible,'excluded_messages'=>$messages-$eligible,'list'=>$list,'next_times'=>Schedule::preview($r['schedule'],$now),'preview'=>['title'=>$sample['title'],'body'=>$sample['body']],'page'=>$page,'limit'=>$limit,'computed_at'=>$now];
    }
    public static function syntheticPreview(array $p): array
    {
        $r=self::normalize($p,false);
        $vars=['system_website_name'=>'测试站点','system_website_url'=>'https://example.invalid',
            'client_username'=>'测试客户','client_company'=>'测试公司','client_id'=>0,
            'matched_product_count'=>1,'product_name'=>'测试商品','product_id'=>0,
            'host_id'=>0,'product_due_time'=>'示例到期时间'];
        return ['channel'=>$r['channel'],'title'=>Content::render($r['title'],$vars,false),
            'body'=>Content::render($r['body'],$vars)];
    }

    /** Load the latest batch for each rule on this page, including rules with no batches. */
    public static function listing(array $filters, array $pagination): array
    {
        $query = Db::name('addon_six_client_care_rule')->where('deleted_at', 0);
        if (!empty($filters['keywords'])) {
            $query->whereLike('title', '%' . mb_substr($filters['keywords'], 0, 120) . '%');
        }
        foreach (['status', 'channel'] as $key) {
            if (!empty($filters[$key])) $query->where($key, $filters[$key]);
        }
        $count = (clone $query)->count();
        $rows = $query->order('id', 'desc')->page(...$pagination)->select()->toArray();
        $latest = [];
        if ($rows) {
            $ids = Db::name('addon_six_client_care_run')->whereIn('rule_id', array_column($rows, 'id'))
                ->field('MAX(id) AS last_id')->group('rule_id')->select()->toArray();
            if ($ids) {
                $runs = Db::name('addon_six_client_care_run')->whereIn('id', array_column($ids, 'last_id'))
                    ->field('id,rule_id,status,scheduled_at,reason')->select()->toArray();
                foreach ($runs as $run) {
                    $ruleId = $run['rule_id'];
                    unset($run['rule_id']);
                    $latest[$ruleId] = $run;
                }
            }
        }
        foreach ($rows as $i => $row) {
            $rows[$i] = self::decode($row);
            $rows[$i]['last_run'] = $latest[$row['id']] ?? null;
        }
        return ['list' => $rows, 'count' => $count];
    }
}
