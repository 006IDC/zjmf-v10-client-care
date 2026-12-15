<?php
namespace addon\six_client_care\service;

use app\admin\model\EmailLogModel;
use app\common\logic\EmailLogic;

final class NativeNotice
{
    public static function send(array $rule, array $delivery, array $client, bool &$externalStarted, callable $commit): array
    {
        $params = [
            'name' => 'six_client_care',
            'client_id' => (int) $client['id'],
            'host_id' => (int) $delivery['host_id'],
            'template_param' => json_decode($delivery['template_vars'], true) ?: [],
            'care_rule_id' => (int) $delivery['rule_id'],
            'care_delivery_id' => (int) $delivery['id'],
            'email' => $client['email'],
        ];
        $data = [
            'email_name' => $rule['interface_name'],
            'email' => $client['email'],
            'subject' => $delivery['title'],
            'message' => $delivery['body'],
            'attachments' => '',
            'template_param' => [],
        ];
        foreach (array_filter(hook('before_email_send', ['param' => $params, 'data' => $data]) ?? []) as $result) {
            if (($result['send'] ?? null) === false) {
                return ['status' => 400, 'cancelled' => true];
            }
        }
        if (!$commit()) {
            return ['status' => 400, 'cancelled' => true];
        }
        $externalStarted = true;
        try {
            $result = (new EmailLogic())->sendBase($data);
        } catch (\Throwable $error) {
            try {
                self::log($data, (int) $client['id'], ['status' => 400, 'msg' => '关怀发送连接异常，受理结果未知；未自动重发']);
            } catch (\Throwable $ignored) {
                // The delivery record remains authoritative if native logging fails.
            }
            throw $error;
        }
        self::log($data, (int) $client['id'], $result);
        unset($result['data']);
        return $result;
    }

    private static function log(array $data, int $clientId, array $result): void
    {
        $accepted = (int) ($result['status'] ?? 0) === 200;
        (new EmailLogModel())->createEmailLog([
            'status' => $accepted ? 1 : 0,
            'fail_reason' => $accepted ? '' : (string) ($result['msg'] ?? '接口未确认受理'),
            'rel_id' => $clientId,
            'type' => 'client',
            'ip' => '',
            'port' => '',
            'subject' => $result['data']['subject'] ?? $data['subject'],
            'message' => $result['data']['message'] ?? $data['message'],
            'to' => $data['email'],
        ]);
    }
}
