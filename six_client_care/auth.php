<?php
$base = 'addon\\six_client_care\\controller\\AdminController::';
return [[ 'title'=>'nav_plugin_addon_six_client_care','url'=>'','description'=>'用户关怀','parent'=>'auth_plugin','child'=>[
    ['title'=>'six_care_view','url'=>'index','auth_rule'=>[$base.'metadata',$base.'clients',$base.'rules',$base.'detail',$base.'preview',$base.'synthetic'],'description'=>'查看规则、名单与预览'],
    ['title'=>'six_care_manage','url'=>'index','auth_rule'=>[$base.'create',$base.'update',$base.'status',$base.'delete',$base.'mode'],'description'=>'新增、编辑、启停与删除推送'],
    ['title'=>'six_care_records','url'=>'','auth_rule'=>[$base.'runs',$base.'deliveries'],'description'=>'查看发送记录'],
    ['title'=>'six_care_retry','url'=>'','auth_rule'=>[$base.'retry'],'description'=>'重试明确未发送的失败记录']
]]];
