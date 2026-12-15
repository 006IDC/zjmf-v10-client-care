<?php
namespace addon\six_client_care\service;
use think\facade\Db;
class Audience
{
    public static function normalize(array $input): array
    {
        $f=['client_ids'=>[],'registered_from'=>'','registered_until'=>'','inactive_days'=>0,'has_host'=>false,'product_ids'=>[],'group_ids'=>[],'module_names'=>[],'host_statuses'=>['Active']];
        if(array_diff(array_keys($input),array_keys($f))) throw new \InvalidArgumentException('包含不支持的人群条件');
        $f=array_merge($f,$input);
        foreach(['client_ids','product_ids','group_ids'] as $key) {
            if(!is_array($f[$key]) || count($f[$key])>1000) throw new \InvalidArgumentException('筛选名单格式不正确或超过1000项');
            foreach($f[$key] as $id) if(filter_var($id,FILTER_VALIDATE_INT)===false || (int)$id<1) throw new \InvalidArgumentException('筛选对象ID必须为正整数');
            $f[$key]=array_values(array_unique(array_map('intval',$f[$key])));
        }
        if(!is_array($f['module_names']) || count($f['module_names'])>100) throw new \InvalidArgumentException('商品接口条件无效');
        foreach($f['module_names'] as $m) if(!is_string($m) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,99}$/',$m)) throw new \InvalidArgumentException('商品接口标识无效');
        if(!is_array($f['host_statuses']) || !$f['host_statuses'] || array_diff($f['host_statuses'],['Active','Pending','Suspended','Grace'])) throw new \InvalidArgumentException('请选择有效的产品状态');
        foreach(['registered_from','registered_until'] as $key) if($f[$key]!=='' && (!is_string($f[$key]) || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$f[$key]) || date('Y-m-d',strtotime($f[$key]))!==$f[$key])) throw new \InvalidArgumentException('注册日期无效');
        if($f['registered_from'] && $f['registered_until'] && $f['registered_from']>$f['registered_until']) throw new \InvalidArgumentException('注册日期范围无效');
        if(filter_var($f['inactive_days'],FILTER_VALIDATE_INT)===false || $f['inactive_days']<0 || $f['inactive_days']>36500) throw new \InvalidArgumentException('未登录天数无效');
        $f['inactive_days']=(int)$f['inactive_days'];
        if(!in_array($f['has_host'],[true,false,0,1,'0','1'],true)) throw new \InvalidArgumentException('产品条件无效');
        $f['has_host']=(bool)$f['has_host'];
        return $f;
    }
    public static function needsHost(array $r): bool { $f=$r['filters']; return $r['granularity']==='host'||$f['has_host']||$f['product_ids']||$f['group_ids']||$f['module_names']; }
    private static function clients(array $r,int $asof)
    {
        $f=$r['filters'];$q=Db::name('client')->where('status',1);
        if($f['client_ids']) $q->whereIn('id',$f['client_ids']);
        if($f['registered_from']) $q->where('create_time','>=',strtotime($f['registered_from'].' 00:00:00'));
        if($f['registered_until']) $q->where('create_time','<',strtotime($f['registered_until'].' +1 day'));
        if($f['inactive_days']) {
            $cutoff=$asof-$f['inactive_days']*86400;
            $q->where(function($q)use($cutoff){$q->where('last_login_time','<=',$cutoff)->where('create_time','<=',$cutoff);});
        }
        return $q;
    }
    public static function clientPage(array $r,int $after,int $max,int $asof,int $limit=100): array
    {
        return self::clients($r,$asof)->where('id','>',$after)->where('id','<=',$max)->field('id,username,status,company,email,receive_email,create_time,last_login_time')->order('id')->limit($limit)->select()->toArray();
    }
    public static function clientMatches(array $r,int $clientId,int $asof): bool { return !!self::clients($r,$asof)->where('id',$clientId)->find() && (!self::needsHost($r) || !!self::hosts($r,$clientId)); }
    public static function hosts(array $r,int $clientId): array
    {
        $f=$r['filters'];
        $q=Db::name('host')->alias('h')->join('product p','p.id=h.product_id')->leftJoin('product_group pg','pg.id=p.product_group_id')->leftJoin('server hs','hs.id=h.server_id')->leftJoin('upstream_product up','up.product_id=p.id')->where('h.client_id',$clientId)->where('h.is_delete',0)->where('h.is_sub',0)->whereIn('h.status',$f['host_statuses']);
        if($f['product_ids']) $q->whereIn('p.id',$f['product_ids']);
        if($f['group_ids']) $q->where(function($q)use($f){$q->whereIn('p.product_group_id',$f['group_ids'])->whereOr('pg.parent_id','in',$f['group_ids']);});
        if($f['module_names']) $q->where(function($q)use($f){
            $q->where(function($q)use($f){$q->where('up.mode','only_api')->whereIn('up.res_module',$f['module_names']);})
              ->whereOr(function($q)use($f){$q->where(function($q){$q->whereNull('up.id')->whereOr('up.mode','<>','only_api');})->where(function($q)use($f){
                  $q->whereIn('hs.module',$f['module_names']);
              });});
        });
        return $q->field('h.id,h.product_id,h.name,h.due_time,p.name product_name')->distinct(true)->order('h.id')->select()->toArray();
    }
    public static function variables(array $c,?array $host,int $matched): array
    {
        $v=['system_website_name'=>(string)configuration('website_name'),'system_website_url'=>(string)configuration('website_url'),'client_username'=>$c['username'],'client_company'=>$c['company'],'client_id'=>$c['id'],'matched_product_count'=>$matched];
        if($host) $v+=['product_name'=>$host['product_name'],'product_id'=>$host['product_id'],'host_id'=>$host['id'],'product_due_time'=>$host['due_time']?date('Y-m-d H:i',(int)$host['due_time']):'无到期日期'];
        return $v;
    }
    public static function rows(array $r,array $c,bool $render=true): array
    {
        $needs=self::needsHost($r);
        $inspectHosts=$needs||in_array('matched_product_count',Content::variables($r['title'].' '.$r['body']),true);
        $hosts=$inspectHosts?self::hosts($r,(int)$c['id']):[];
        if($needs&&!$hosts) return [];
        $objects=$r['granularity']==='host'?$hosts:[null];$result=[];
        $reason=Catalog::recipient($c,$r);
        foreach($objects as $h){
            if(!$render) {
                $result[]=['client_id'=>(int)$c['id'],'username'=>$c['username'],'contact'=>Catalog::masked($c,$r['channel']),'host_id'=>$h?(int)$h['id']:0,'host_name'=>$h?$h['name']:'','matched_product_count'=>$inspectHosts?count($hosts):null,'eligible'=>$reason==='','reason'=>$reason];
                continue;
            }
            $v=self::variables($c,$h,count($hosts));
            $title=mb_substr(preg_replace('/[\r\n\x00]/',' ',Content::render($r['title'],$v,false)),0,255);
            $result[]=['client_id'=>(int)$c['id'],'username'=>$c['username'],'contact'=>Catalog::masked($c,$r['channel']),'host_id'=>$h?(int)$h['id']:0,'host_name'=>$h?$h['name']:'','matched_product_count'=>$inspectHosts?count($hosts):null,'eligible'=>$reason==='','reason'=>$reason,'title'=>$title,'body'=>Content::render($r['body'],$v),'template_vars'=>$v];
        }
        return $result;
    }
}
