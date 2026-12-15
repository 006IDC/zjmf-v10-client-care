<?php
namespace addon\six_client_care\service;
use think\facade\Db;
class Schema
{
    public static function install(): void
    {
        $prefix = (string) config('database.connections.mysql.prefix');
        if (!$prefix) $prefix = 'idcsmart_';
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $prefix)) throw new \RuntimeException('无效数据库表前缀');
        $tables = [
            'rule' => "id bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '记录编号',
                title varchar(120) NOT NULL COMMENT '标题',
                channel varchar(12) NOT NULL COMMENT '发送渠道',
                interface_name varchar(80) NOT NULL DEFAULT '' COMMENT '发送接口',
                body mediumtext NOT NULL COMMENT '正文',
                granularity varchar(10) NOT NULL COMMENT '发送粒度',
                filters text NOT NULL COMMENT '客户筛选条件',
                schedule text NOT NULL COMMENT '发送计划',
                authorization text NOT NULL COMMENT '操作授权快照',
                status varchar(12) NOT NULL DEFAULT 'draft' COMMENT '状态',
                version int unsigned NOT NULL DEFAULT 1 COMMENT '规则版本',
                next_run_at bigint NOT NULL DEFAULT 0 COMMENT '下次执行时间',
                last_error varchar(500) NOT NULL DEFAULT '' COMMENT '上次失败原因',
                created_at bigint NOT NULL COMMENT '创建时间',
                updated_at bigint NOT NULL COMMENT '更新时间',
                deleted_at bigint NOT NULL DEFAULT 0 COMMENT '删除时间',
                PRIMARY KEY(id),
                KEY due(status,next_run_at)",
            'run' => "id bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '记录编号',
                rule_id bigint unsigned NOT NULL COMMENT '规则编号',
                scheduled_at bigint NOT NULL COMMENT '计划执行时间',
                rule_version int unsigned NOT NULL COMMENT '执行时规则版本',
                snapshot mediumtext NOT NULL COMMENT '规则快照',
                status varchar(12) NOT NULL DEFAULT 'building' COMMENT '状态',
                cursor_id bigint NOT NULL DEFAULT 0 COMMENT '已处理游标',
                cutoff_id bigint NOT NULL DEFAULT 0 COMMENT '扫描上限',
                created_at bigint NOT NULL COMMENT '创建时间',
                finished_at bigint NOT NULL DEFAULT 0 COMMENT '完成时间',
                reason varchar(500) NOT NULL DEFAULT '' COMMENT '处理原因',
                PRIMARY KEY(id),
                UNIQUE KEY occurrence(rule_id,scheduled_at),
                KEY building(status,id)",
            'delivery' => "id bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '记录编号',
                run_id bigint unsigned NOT NULL COMMENT '执行批次编号',
                rule_id bigint unsigned NOT NULL COMMENT '规则编号',
                client_id bigint unsigned NOT NULL COMMENT '客户编号',
                host_id bigint unsigned NOT NULL DEFAULT 0 COMMENT '实例编号',
                username varchar(255) NOT NULL DEFAULT '' COMMENT '客户名称',
                contact varchar(255) NOT NULL DEFAULT '' COMMENT '联系地址',
                title varchar(255) NOT NULL COMMENT '标题',
                body mediumtext NOT NULL COMMENT '正文',
                template_vars text NOT NULL COMMENT '模板变量',
                status varchar(12) NOT NULL DEFAULT 'pending' COMMENT '状态',
                reason varchar(500) NOT NULL DEFAULT '' COMMENT '处理原因',
                attempt int NOT NULL DEFAULT 0 COMMENT '尝试次数',
                queued_at bigint NOT NULL DEFAULT 0 COMMENT '入队时间',
                lease_until bigint NOT NULL DEFAULT 0 COMMENT '处理占用截止时间',
                created_at bigint NOT NULL COMMENT '创建时间',
                finished_at bigint NOT NULL DEFAULT 0 COMMENT '完成时间',
                PRIMARY KEY(id),
                UNIQUE KEY recipient(run_id,client_id,host_id),
                KEY dispatch(status,queued_at),
                KEY history(run_id,id)",
            'message' => "id bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '记录编号',
                delivery_id bigint unsigned NOT NULL COMMENT '投递记录编号',
                client_id bigint unsigned NOT NULL COMMENT '客户编号',
                title varchar(255) NOT NULL COMMENT '标题',
                body mediumtext NOT NULL COMMENT '正文',
                created_at bigint NOT NULL COMMENT '创建时间',
                read_at bigint NOT NULL DEFAULT 0 COMMENT '阅读时间',
                deleted_at bigint NOT NULL DEFAULT 0 COMMENT '删除时间',
                PRIMARY KEY(id),
                UNIQUE KEY delivery(delivery_id),
                KEY inbox(client_id,deleted_at,id)",
            'setting' => "id tinyint unsigned NOT NULL PRIMARY KEY COMMENT '记录编号',
                live_delivery tinyint(1) NOT NULL DEFAULT 0 COMMENT '是否实际发送',
                updated_at bigint NOT NULL DEFAULT 0 COMMENT '更新时间'"
        ];
        foreach ($tables as $name => $ddl) Db::execute('CREATE TABLE IF NOT EXISTS `'.$prefix.'addon_six_client_care_'.$name.'` ('.$ddl.') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        Db::execute('INSERT IGNORE INTO `'.$prefix.'addon_six_client_care_setting` (`id`,`live_delivery`,`updated_at`) VALUES (1,'.(config('six_client_care.live_delivery') === true ? '1' : '0').','.time().')');
    }
    public static function pauseAll(): void
    {
        Db::transaction(function () {
            // Dispatch commits under the rule row lock before contacting a
            // provider. Take the same locks, then a current read of sending
            // work: an old transaction snapshot must not miss a committed send.
            Db::name('addon_six_client_care_rule')->where('deleted_at',0)->order('id')->lock(true)->column('id');
            if (Db::name('addon_six_client_care_delivery')->where('status','sending')->lock(true)->find()) {
                throw new \RuntimeException('仍有关怀投递正在执行，请待结果回写后再卸载；未取消或重发通知');
            }
            Db::name('addon_six_client_care_rule')->where('deleted_at',0)->update(['status'=>'paused','next_run_at'=>0,'updated_at'=>time()]);
            Db::name('addon_six_client_care_delivery')->where('status','pending')->update(['status'=>'cancelled','reason'=>'插件停用或卸载','finished_at'=>time()]);
            Db::name('addon_six_client_care_run')->whereIn('status',['building','ready'])->update(['status'=>'cancelled','finished_at'=>time()]);
        });
    }
}
