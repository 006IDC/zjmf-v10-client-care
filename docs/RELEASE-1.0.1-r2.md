# 用户关怀 1.0.1-r2 安装包修订

移除安装包中已停用的离线升级清单。插件运行文件和系统内版本 1.0.1 均未变化，已安装同版本的站点无需操作。

适用于智简魔方 V10 10.7.5 默认模板。全新安装时，将安装包中的 `addon` 目录解压到 `public/plugins/`，确认插件位于 `public/plugins/addon/six_client_care/`。

已安装其他版本的站点请勿直接覆盖。升级前暂停相关任务，备份站点文件、数据库和队列，先在站点副本验证从同标识 1.0.0 r2 通过智简魔方后台升级的流程。恢复时使用同一时间点的备份，刷新缓存并核对记录后再恢复任务。 恢复投递前先核对发送记录，避免重复通知。

[下载安装包](https://github.com/006IDC/zjmf-v10-client-care/releases/download/v1.0.1-r2/six_client_care-1.0.1.zip) · [SHA-256 校验文件](https://github.com/006IDC/zjmf-v10-client-care/releases/download/v1.0.1-r2/SHA256SUMS.txt) · [应用市场](https://my.idcsmart.com/shop/shop_detail.html?id=2818)
