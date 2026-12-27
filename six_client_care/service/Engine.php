<?php
namespace addon\six_client_care\service;
use app\common\model\TaskWaitModel;
use think\facade\Db;
class Engine
{
    const TASK_TYPE='addon_six_client_care_delivery';
    private const MAX_RETRIES=3;
    private const BUILD_PAGES_PER_TICK=10;
    private const QUEUE_TASKS_PER_TICK=200;
    private const TICK_WORK_SECONDS=20;
    public function tick(): void
    {
        if(!Catalog::enabled()) return;
        $workUntil=microtime(true)+self::TICK_WORK_SECONDS;
        $now=time();
        $expired=Db::name('addon_six_client_care_delivery')->where('status','sending')->where('lease_until','<',$now)->limit(200)->column('id');
        foreach($expired as $id) {
            if(microtime(true)>=$workUntil) break;
            Db::transaction(function()use($id,$now){
                // A local inbox insert and its delivery state commit in one transaction.
                // Lock the rule before the delivery, as dispatch and pause do.
                $initial=Db::name('addon_six_client_care_delivery')->where('id',$id)->find();
                if(!$initial) return;
                $rule=Db::name('addon_six_client_care_rule')->where('id',$initial['rule_id'])->lock(true)->find();
                $d=Db::name('addon_six_client_care_delivery')->where('id',$id)->where('status','sending')
                    ->where('lease_until','<',$now)->lock(true)->find();
                if(!$d) return;
                $run=Db::name('addon_six_client_care_run')->where('id',$d['run_id'])->find();
                $snapshot=$run ? json_decode($run['snapshot'],true) : null;
                if(($snapshot['channel']??'')==='inbox') {
                    $sent=Db::name('addon_six_client_care_message')->where('delivery_id',$id)->find();
                    if($sent) {
                        $changes=['status'=>'inbox','reason'=>'站内信已保存','lease_until'=>0,'finished_at'=>$now];
                    } elseif(!$this->canDispatch($run,$rule)) {
                        $changes=['status'=>'cancelled','reason'=>'规则失效或超过本批投递时限','lease_until'=>0,'finished_at'=>$now];
                    } elseif((int)$d['attempt']>=self::MAX_RETRIES) {
                        $changes=['status'=>'failed','reason'=>'站内信投递中断次数已达上限，未自动重试','lease_until'=>0,'finished_at'=>$now];
                    } else {
                        $changes=['status'=>'pending','attempt'=>(int)$d['attempt']+1,'queued_at'=>0,'lease_until'=>0,'reason'=>'站内信投递中断，待重新领取'];
                    }
                    Db::name('addon_six_client_care_delivery')->where('id',$id)->update($changes);
                    return;
                }
                Db::name('addon_six_client_care_delivery')->where('id',$id)
                    ->update(['status'=>'unknown','reason'=>'发送进程中断或结果回写超时，需核对；未自动重发','finished_at'=>$now]);
            });
        }
        foreach(Db::name('addon_six_client_care_run')->whereIn('status',['building','ready'])->order('id')->limit(100)->select()->toArray() as $run) {
            if(microtime(true)>=$workUntil) break;
            if(!$this->withinWindow($run)) $this->expire($run);
        }
        foreach(Db::name('addon_six_client_care_rule')->where('status','enabled')->where('deleted_at',0)->where('next_run_at','>',0)->where('next_run_at','<=',$now)->order('next_run_at')->limit(20)->select()->toArray() as $r) {
            if(microtime(true)>=$workUntil) break;
            $checkedVersion=null;
            try { $this->start((int)$r['id'],$now,$checkedVersion); }
            catch(\InvalidArgumentException $e) { if($checkedVersion!==null) $this->ruleError((int)$r['id'],$e->getMessage(),$checkedVersion); }
        }
        $building=Db::name('addon_six_client_care_run')->where('status','building')->order('id')->limit(10)->select()->toArray();
        for($page=0;$building && $page<self::BUILD_PAGES_PER_TICK && microtime(true)<$workUntil;++$page) {
            $run=$building[$page%count($building)];
            try { $this->build((int)$run['id']); }
            catch(\InvalidArgumentException $e) { $this->ruleError((int)$run['rule_id'],$e->getMessage(),(int)$run['rule_version']); }
        }
        // The core queue is only a wake-up mechanism. It never owns delivery state.
        // Select runnable batches before limiting, even when older tasks are already queued.
        $waiting=Db::name('addon_six_client_care_delivery')->alias('d')
            ->join('addon_six_client_care_run r','r.id=d.run_id')
            ->where('r.status','ready')->where('d.status','pending')->where('d.queued_at','<',$now-300)
            ->field('d.run_id, MIN(d.queued_at) AS oldest, COUNT(*) AS waiting')->group('d.run_id')->order('oldest ASC, waiting ASC, d.run_id ASC')
            ->limit(100)->select()->toArray();
        $ready=[];
        if($waiting) {
            $runs=Db::name('addon_six_client_care_run')->where('status','ready')
                ->whereIn('id',array_column($waiting,'run_id'))->select()->toArray();
            $byId=array_column($runs,null,'id');
            foreach($waiting as $row) if(isset($byId[$row['run_id']])) $ready[]=$byId[$row['run_id']];
        }
        $remaining=self::QUEUE_TASKS_PER_TICK;$runsLeft=count($ready);
        foreach($ready as $run) {
            if(microtime(true)>=$workUntil) break;
            if(!$this->withinWindow($run)) {$this->expire($run);continue;}
            $perRun=max(1,intdiv($remaining,$runsLeft--));
            $batch=Db::name('addon_six_client_care_delivery')->where('run_id',$run['id'])
                ->where('status','pending')->where('queued_at','<',$now-300)
                ->field('id,attempt,queued_at')->order('queued_at ASC, id ASC')->limit($perRun)->select()->toArray();
            $active=$this->activeTasks($batch);
            foreach($batch as $d) {
                if(microtime(true)>=$workUntil) break;
                --$remaining;
                $stamp=Db::name('addon_six_client_care_delivery')->where('id',$d['id'])->where('status','pending')->where('queued_at',$d['queued_at'])->update(['queued_at'=>$now]);
                if(!$stamp || isset($active[$d['id']][$d['attempt']])) continue;
                $res=add_task(['type'=>self::TASK_TYPE,'rel_id'=>$d['id'],'description'=>'用户关怀投递 #'.$d['id'],'task_data'=>['delivery_id'=>(int)$d['id'],'attempt'=>(int)$d['attempt']]]);
                if(($res['status']??0)!==200) Db::name('addon_six_client_care_delivery')->where('id',$d['id'])->where('status','pending')->where('queued_at',$now)->update(['queued_at'=>0]);
            }
        }
        foreach(Db::name('addon_six_client_care_run')->where('status','ready')->limit(100)->select()->toArray() as $run) {
            if(microtime(true)>=$workUntil) break;
            $this->finish((int)$run['id']);
        }
    }
    // Slow workers can legitimately keep a task for more than five minutes.
    // Check only previously queued deliveries, in one read per batch.
    private function activeTasks(array $batch): array
    {
        $ids=[];
        foreach($batch as $row) if($row['queued_at']>0) $ids[]=$row['id'];
        if(!$ids) return [];
        $tasks=(new TaskWaitModel())->where('type',self::TASK_TYPE)->whereIn('rel_id',$ids)
            ->whereIn('status',['Wait','Exec'])->field('rel_id,task_data')->select()->toArray();
        $active=[];
        foreach($tasks as $task) {
            $data=json_decode($task['task_data'],true);
            if(isset($data['attempt'])) $active[$task['rel_id']][$data['attempt']]=true;
        }
        return $active;
    }
    protected function start(int $id,int $now,?int &$checkedVersion=null): void
    {
        Db::transaction(function()use($id,$now,&$checkedVersion){
            $row=Db::name('addon_six_client_care_rule')->where('id',$id)->lock(true)->find();
            if(!$row || $row['status']!=='enabled' || $row['deleted_at'] || !$row['next_run_at'] || $row['next_run_at']>$now || !Catalog::enabled()) return;
            $checkedVersion=(int)$row['version'];
            $r=Rules::decode($row);Authorization::context($r);Catalog::channel($r);Catalog::refs($r['filters']);
            $r['live_delivery']=Catalog::liveDelivery(true);
            $scheduled=(int)$r['next_run_at'];
            $missed=$now >= $scheduled+60*(int)$r['schedule']['dispatch_window_minutes'];
            if(!Db::name('addon_six_client_care_run')->where('rule_id',$id)->where('scheduled_at',$scheduled)->find()) {
                Db::name('addon_six_client_care_run')->insert(['rule_id'=>$id,'scheduled_at'=>$scheduled,'rule_version'=>$r['version'],'snapshot'=>json_encode($r,JSON_UNESCAPED_UNICODE),'status'=>$missed?'missed':'building','cutoff_id'=>(int)Db::name('client')->max('id'),'created_at'=>$now,'finished_at'=>$missed?$now:0,'reason'=>$missed?'超过本批投递时限，未补发':'']);
            }
            $next=Schedule::next($r['schedule'],$now);
            Db::name('addon_six_client_care_rule')->where('id',$id)->update(['next_run_at'=>$next?:0,'status'=>$next?'enabled':'ended','updated_at'=>$now]);
        });
    }
    protected function build(int $runId): void
    {
        Db::transaction(function()use($runId){
            $run=Db::name('addon_six_client_care_run')->where('id',$runId)->lock(true)->find();
            if(!$run || $run['status']!=='building') return;
            if(!$this->withinWindow($run)) {$this->expire($run);return;}
            $r=json_decode($run['snapshot'],true);Authorization::context($r);
            if(!$this->validRule($run)) {Db::name('addon_six_client_care_run')->where('id',$runId)->update(['status'=>'cancelled','finished_at'=>time()]);return;}
            $batch=Audience::clientPage($r,(int)$run['cursor_id'],(int)$run['cutoff_id'],(int)$run['created_at']);$cursor=(int)$run['cursor_id'];
            foreach($batch as $c) {
                $cursor=(int)$c['id'];
                foreach(Audience::rows($r,$c) as $row) {
                    if(Db::name('addon_six_client_care_delivery')->where('run_id',$runId)->where('client_id',$row['client_id'])->where('host_id',$row['host_id'])->find()) continue;
                    Db::name('addon_six_client_care_delivery')->insert(['run_id'=>$runId,'rule_id'=>$run['rule_id'],'client_id'=>$row['client_id'],'host_id'=>$row['host_id'],'username'=>$row['username'],'contact'=>$row['contact'],'title'=>$row['title'],'body'=>$row['body'],'template_vars'=>json_encode($row['template_vars'],JSON_UNESCAPED_UNICODE),'status'=>$row['eligible']?'pending':'skipped','reason'=>$row['reason'],'created_at'=>time(),'finished_at'=>$row['eligible']?0:time()]);
                }
            }
            Db::name('addon_six_client_care_run')->where('id',$runId)->update(['cursor_id'=>$cursor,'status'=>count($batch)<100?'ready':'building']);
        });
    }
    private function canDispatch($run,$rule): bool
    {
        return $run && $run['status']==='ready' && $this->withinWindow($run)
            && $rule && !$rule['deleted_at'] && in_array($rule['status'],['enabled','ended'],true)
            && (int)$rule['version']===(int)$run['rule_version'];
    }
    protected function validRule(array $run): bool
    {
        if(!Catalog::enabled()) return false;
        $r=Db::name('addon_six_client_care_rule')->where('id',$run['rule_id'])->find();
        return $r && !$r['deleted_at'] && in_array($r['status'],['enabled','ended'],true) && (int)$r['version']===(int)$run['rule_version'];
    }
    protected function withinWindow(array $run): bool
    {
        $snapshot=json_decode($run['snapshot'] ?? '{}',true);
        return time()<(int)$run['scheduled_at']+60*(int)($snapshot['schedule']['dispatch_window_minutes']??60);
    }
    protected function expire(array $run): void
    {
        $reason='超过本批投递时限，未补发';
        Db::name('addon_six_client_care_delivery')->where('run_id',$run['id'])->where('status','pending')->update(['status'=>'cancelled','reason'=>$reason,'finished_at'=>time()]);
        Db::name('addon_six_client_care_run')->where('id',$run['id'])->whereIn('status',['building','ready'])->update(['status'=>'cancelled','reason'=>$reason,'finished_at'=>time()]);
    }
    protected function ruleError(int $id,string $message,int $expectedVersion): void
    {
        Db::transaction(function()use($id,$message,$expectedVersion){
            $current=Db::name('addon_six_client_care_rule')->where('id',$id)->lock(true)->find();
            if(!$current || $current['deleted_at'] || (int)$current['version']!==$expectedVersion) return;
            Db::name('addon_six_client_care_rule')->where('id',$id)->update(['status'=>'error','next_run_at'=>0,'last_error'=>mb_substr($message,0,500),'updated_at'=>time()]);Rules::cancel($id,'规则配置失效');
        });
    }
    protected function state(int $id,string $status,string $reason,int $attempt): void
    {
        Db::name('addon_six_client_care_delivery')->where('id',$id)->where('attempt',$attempt)->where('status','sending')
            ->update(['status'=>$status,'reason'=>mb_substr($reason,0,500),'lease_until'=>0,'finished_at'=>time()]);
    }
    // Keep the reviewed batch text. Never deliver product data that no longer matches.
    private function snapshotMismatch(array $rule,array $delivery,array $client): string
    {
        $used=Content::variables($rule['title'].' '.$rule['body']);
        $keys=array_intersect($used,['product_id','product_name','product_due_time','matched_product_count']);
        if(!$keys && !$delivery['host_id']) return '';
        $hosts=Audience::hosts($rule,(int)$client['id']);
        $host=null;
        if($delivery['host_id']) {
            foreach($hosts as $row) {
                if((int)$row['id']===(int)$delivery['host_id']) { $host=$row; break; }
            }
            if(!$host) return '发送前产品已不满足筛选条件';
        }
        $current=Audience::variables($client,$host,count($hosts));
        $saved=json_decode($delivery['template_vars'],true);
        foreach($keys as $key) {
            if(!isset($saved[$key],$current[$key]) || (string)$current[$key]!== (string)$saved[$key]) {
                return '消息中的产品信息已变化，请核对后重新生成';
            }
        }
        return '';
    }
    public function deliver(int $id,int $attempt): void
    {
        if(!$id) return;
        // The rule lock orders pause against dispatch commitment, without holding locks across a provider call.
        $claimed=Db::transaction(function()use($id,$attempt){
            $d=Db::name('addon_six_client_care_delivery')->where('id',$id)->find();if(!$d)return false;
            $currentRule=Db::name('addon_six_client_care_rule')->where('id',$d['rule_id'])->lock(true)->find();
            $run=Db::name('addon_six_client_care_run')->where('id',$d['run_id'])->find();
            if(!Catalog::enabled()) return false; // Disabled plugin leaves pending work paused within its deadline.
            if($run && $run['status']==='building') return false; // An early wake-up must not consume a not-yet-ready recipient.
            if(!$this->canDispatch($run,$currentRule)) {
                Db::name('addon_six_client_care_delivery')->where('id',$id)->where('status','pending')->update(['status'=>'cancelled','reason'=>'规则失效或超过本批投递时限','finished_at'=>time()]);return false;
            }
            return !!Db::name('addon_six_client_care_delivery')->where('id',$id)->where('attempt',$attempt)->where('status','pending')->update(['status'=>'sending','lease_until'=>time()+300]);
        });
        if(!$claimed) return;
        $externalStarted=false;$run=null;
        try {
            $d=Db::name('addon_six_client_care_delivery')->where('id',$id)->find();
            $run=Db::name('addon_six_client_care_run')->where('id',$d['run_id'])->find();
            if(!$run || $run['status']==='building' || !$this->validRule($run)) {$this->state($id,'cancelled','规则已停用、修改或插件已卸载',$attempt);return;}
            $r=json_decode($run['snapshot'],true);Authorization::context($r);Catalog::refs($r['filters']);Catalog::channel($r);
            $c=Db::name('client')->where('id',$d['client_id'])->field('id,username,status,company,email,receive_email,create_time,last_login_time')->find();
            $reason=$c?Catalog::recipient($c,$r):'客户已不存在';
            if(!$reason && !Audience::clientMatches($r,(int)$d['client_id'],time())) $reason='客户已不满足人群条件';
            if(!$reason && Audience::needsHost($r)) {
                $hosts=Audience::hosts($r,(int)$d['client_id']);
                if(!$hosts || ($d['host_id'] && !in_array((int)$d['host_id'],array_map('intval',array_column($hosts,'id')),true))) $reason='产品已不满足筛选条件';
            }
            if($reason){$this->state($id,'skipped',$reason,$attempt);return;}
            if(!$this->validRule($run)||!$this->withinWindow($run)) {$this->state($id,'cancelled','发送前规则已停用或超过投递时限',$attempt);return;}
            // Freeze each occurrence's mode so a config change does not send queued simulations.
            if (!Catalog::liveDelivery() || !Catalog::runLiveDelivery((int)$run['id'])) {
                $this->state($id,'simulated','模拟投递完成',$attempt);
                return;
            }
            // External hooks may outlive the claim. Recheck under the same locks
            // as inbox delivery, then release them before calling the provider.
            $commit=function()use($id,$attempt,$d,$run,$r,$c){
                return Db::transaction(function()use($id,$attempt,$d,$run,$r,$c){
                    Db::name('addon_six_client_care_rule')->where('id',$run['rule_id'])->lock(true)->find();
                    // Commit dispatch against the current mode and frozen run snapshot.
                    $live=Catalog::liveDelivery(true);
                    $runLive=Catalog::runLiveDelivery((int)$run['id'],true);
                    if(!$live || !$runLive) {$this->state($id,'simulated','模拟投递完成',$attempt);return false;}
                    if(!$this->validRule($run)) {$this->state($id,'cancelled','发送前规则已停用',$attempt);return false;}
                    Authorization::context($r);
                    if(!Audience::clientMatches($r,(int)$d['client_id'],time())) {$this->state($id,'skipped','发送前客户已不满足授权及人群条件',$attempt);return false;}
                    $latest=Db::name('client')->where('id',$d['client_id'])
                        ->field('id,username,status,company,email,receive_email,create_time,last_login_time')->lock(true)->find();
                    $reason=$latest?Catalog::recipient($latest,$r):'客户已不存在';
                    if(!$reason && $r['channel']==='email' && $latest['email']!==$c['email']) {
                        $reason='发送前收件邮箱已变更';
                    }
                    if(!$reason) $reason=$this->snapshotMismatch($r,$d,$latest);
                    if($reason) {
                        $this->state($id,'skipped',$reason,$attempt);
                        return false;
                    }
                    // The lease sweep and dispatch must agree on who owns this attempt.
                    $claim=Db::name('addon_six_client_care_delivery')->where('id',$id)
                        ->where('attempt',$attempt)->where('status','sending')->lock(true)->find();
                    if(!$claim || (int)$claim['lease_until']<time()) return false;
                    if(!$this->withinWindow($run)) {$this->state($id,'cancelled','超过本批投递时限，未补发',$attempt);return false;}
                    if($r['channel']!=='inbox') return true;
                    if(!Db::name('addon_six_client_care_message')->where('delivery_id',$id)->find()) Db::name('addon_six_client_care_message')->insert(['delivery_id'=>$id,'client_id'=>$d['client_id'],'title'=>$d['title'],'body'=>Content::sanitize($d['body']),'created_at'=>time()]);
                    $this->state($id,'inbox','',$attempt);
                    return true;
                });
            };
            if($r['channel']==='inbox') {
                $commit();
            } else {
                $result=NativeNotice::send($r,$d,$c,$externalStarted,$commit);
                if(!empty($result['cancelled'])) {$this->state($id,'skipped','原生发送前规则已取消发送',$attempt);return;}
                if((int)($result['status']??0)===200) $this->state($id,'accepted','',$attempt);
                else $this->state($id,'unknown','接口未确认受理；请在邮件服务商核对，未自动重发',$attempt);
            }
        } catch(\InvalidArgumentException $e) { $this->state($id,$externalStarted?'unknown':'failed',$externalStarted?'发送结果未知，请核对接口记录':$e->getMessage(),$attempt); }
        catch(\Throwable $e) { $this->state($id,$externalStarted?'unknown':'failed',$externalStarted?'发送连接异常，结果未知，未自动重发':'发送前检查失败，未调用外部接口',$attempt); }
        finally { if($run) $this->finish((int)$run['id']); }
    }
    protected function finish(int $runId): void
    {
        if(!Db::name('addon_six_client_care_delivery')->where('run_id',$runId)->whereIn('status',['pending','sending'])->find()) Db::name('addon_six_client_care_run')->where('id',$runId)->where('status','ready')->update(['status'=>'done','finished_at'=>time()]);
    }
    public function retry(int $id): array
    {
        return Db::transaction(function()use($id){
            // Match dispatch/change lock order so a completed pause cannot be undone by retry.
            $initial=Db::name('addon_six_client_care_delivery')->where('id',$id)->find();
            if(!$initial) throw new \InvalidArgumentException('投递记录不存在');
            $currentRule=Db::name('addon_six_client_care_rule')->where('id',$initial['rule_id'])->lock(true)->find();
            $d=Db::name('addon_six_client_care_delivery')->where('id',$id)->lock(true)->find();
            if(!$d || $d['status']!=='failed') throw new \InvalidArgumentException('仅能重试确认未外发的失败记录；结果未知不能直接重发');
            if((int)$d['attempt']>=self::MAX_RETRIES) throw new \InvalidArgumentException('已达到投递重试上限');
            $run=Db::name('addon_six_client_care_run')->where('id',$d['run_id'])->find();
            if(!$run || !$currentRule || $currentRule['deleted_at'] || !in_array($currentRule['status'],['enabled','ended'],true) || (int)$currentRule['version']!==(int)$run['rule_version'] || !Catalog::enabled() || !$this->withinWindow($run)) throw new \InvalidArgumentException('规则已变更、停用或投递时限已过，不能重试历史版本');
            Db::name('addon_six_client_care_delivery')->where('id',$id)->update(['status'=>'pending','attempt'=>(int)$d['attempt']+1,'queued_at'=>0,'finished_at'=>0,'reason'=>'']);
            Db::name('addon_six_client_care_run')->where('id',$d['run_id'])->update(['status'=>'ready','finished_at'=>0]);
            return ['id'=>$id];
        });
    }

    /** Summarize only the batches visible on the current page. */
    public static function runs(int $ruleId, array $pagination): array
    {
        $query = Db::name('addon_six_client_care_run');
        if ($ruleId) $query->where('rule_id', $ruleId);
        $count = (clone $query)->count();
        $rows = $query->field('id,rule_id,scheduled_at,status,created_at,finished_at,reason')
            ->order('id', 'desc')->page(...$pagination)->select()->toArray();
        $counts = [];
        if ($rows) {
            $totals = Db::name('addon_six_client_care_delivery')->whereIn('run_id', array_column($rows, 'id'))
                ->field('run_id,status,COUNT(*) AS total')->group('run_id,status')->select()->toArray();
            foreach ($totals as $total) {
                $counts[$total['run_id']][$total['status']] = $total['total'];
            }
        }
        foreach ($rows as $i => $row) $rows[$i]['counts'] = $counts[$row['id']] ?? [];
        return ['list' => $rows, 'count' => $count];
    }

    public static function deliveries(int $runId, array $pagination): array
    {
        $run=Db::name('addon_six_client_care_run')->where('id',$runId)->find();
        if(!$run) throw new \InvalidArgumentException('发送批次不存在');
        $q=Db::name('addon_six_client_care_delivery')->alias('delivery')->where('delivery.run_id',$runId);
        $count=(clone $q)->count();
        $rows=$q->leftJoin('addon_six_client_care_message message','message.delivery_id=delivery.id')
            ->field('delivery.id,delivery.run_id,delivery.client_id,delivery.host_id,delivery.username,delivery.contact,delivery.status,delivery.reason,delivery.attempt,delivery.created_at,delivery.finished_at,message.read_at')
            ->order('delivery.id')->page(...$pagination)->select()->toArray();
        return ['list'=>$rows,'count'=>$count];
    }
}
