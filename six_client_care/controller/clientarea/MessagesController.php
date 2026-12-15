<?php
namespace addon\six_client_care\controller\clientarea;
use app\event\controller\PluginBaseController;
use addon\six_client_care\service\Catalog;
use addon\six_client_care\service\Content;
use think\facade\Db;
class MessagesController extends PluginBaseController
{
    protected function run(callable $fn)
    {
        $id=get_client_id(false);
        if(!$id) return json(['status'=>401,'msg'=>'请先登录']);
        if($id!==get_client_id() || !Catalog::enabled()) return json(['status'=>404,'msg'=>'请使用本人主账户访问关怀消息']);
        try { return json(['status'=>200,'msg'=>'操作成功','data'=>$fn($id)]); }
        catch(\InvalidArgumentException $e){return json(['status'=>404,'msg'=>$e->getMessage()],404);}
        catch(\Throwable $e){return json(['status'=>500,'msg'=>'消息读取失败，请重试'],500);}
    }
    protected function owned(int $clientId){return Db::name('addon_six_client_care_message')->where('client_id',$clientId)->where('deleted_at',0);}
    public function index(){return $this->run(function($id){
        $page=max(1,(int)$this->request->param('page',1));$limit=max(1,min(100,(int)$this->request->param('limit',20)));$q=$this->owned($id);
        if($this->request->param('unread'))$q->where('read_at',0);
        $count=(clone $q)->count();return ['list'=>$q->field('id,title,created_at,read_at')->order('id','desc')->page($page,$limit)->select()->toArray(),'count'=>$count,'unread'=>$this->owned($id)->where('read_at',0)->count()];
    });}
    public function detail(){return $this->run(function($id){
        $m=$this->owned($id)->where('id',(int)$this->request->param('id'))->field('id,title,body,created_at,read_at')->find();if(!$m)throw new \InvalidArgumentException('消息不存在');$m['body']=Content::sanitize($m['body']);return $m;
    });}
    public function read(){return $this->run(function($id){
        $mid=(int)$this->request->param('id');if(!$this->owned($id)->where('id',$mid)->find())throw new \InvalidArgumentException('消息不存在');
        $this->owned($id)->where('id',$mid)->where('read_at',0)->update(['read_at'=>time()]);return ['id'=>$mid];
    });}
    public function delete(){return $this->run(function($id){
        $mid=(int)$this->request->param('id');if(!$this->owned($id)->where('id',$mid)->find())throw new \InvalidArgumentException('消息不存在');
        $this->owned($id)->where('id',$mid)->update(['deleted_at'=>time()]);return ['id'=>$mid];
    });}
}
