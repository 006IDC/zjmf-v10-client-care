<?php
use think\facade\Route;
Route::group(DIR_ADMIN.'/v1/six_client_care',function () {
    $base='\\addon\\six_client_care\\controller\\AdminController@';
    $routes=[['get','metadata','metadata'],['put','mode','mode'],['get','clients','clients'],['get','rules','rules'],['post','rules','create'],['post','preview','preview'],['post','synthetic','synthetic'],['get','rules/:id','detail'],['put','rules/:id','update'],['delete','rules/:id','delete'],['put','rules/:id/status','status'],['get','runs','runs'],['get','deliveries','deliveries'],['post','deliveries/:id/retry','retry']];
    foreach($routes as $r) Route::rule($r[1],$base.$r[2],strtoupper($r[0]))->append(['_plugin'=>'six_client_care','_controller'=>'admin','_action'=>$r[2]]);
})->middleware(\app\http\middleware\ParamFilter::class)->middleware(\app\http\middleware\CheckAdmin::class);
Route::group('console/v1/six_client_care',function () {
    $base='\\addon\\six_client_care\\controller\\clientarea\\MessagesController@';
    foreach([['GET','messages','index'],['GET','messages/:id','detail'],['PUT','messages/:id','read'],['DELETE','messages/:id','delete']] as $r) Route::rule($r[1],$base.$r[2],$r[0])->append(['_plugin'=>'six_client_care','_controller'=>'messages','_action'=>$r[2]]);
})->middleware(\app\http\middleware\ParamFilter::class)->middleware(\app\http\middleware\CheckHome::class);
