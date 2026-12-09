<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use app\common\logic\BaseLogic;
use think\facade\Db;

/** 报货调度、送货安排及任务组投影。 */
final class FulfillmentTaskLogic extends BaseLogic
{
    private const FINISHED = ['recovered', 'ready_to_bill', 'completed', 'cancelled'];

    /** 在报货事务中同步本单的调度组。 */
    public static function syncForReport(int $reportId): void
    {
        $tenantId = self::tenantId();
        $report = Db::name('customer_report')->where('tenant_id', $tenantId)->where('id', $reportId)->whereNull('delete_time')->find();
        if (!$report) {
            return;
        }
        if (in_array((string)$report['status'], ['cancelled', 'fulfilled_undelivered'], true)) {
            return;
        }
        $now = time();
        $deliveryDate = self::date((string)($report['delivery_date'] ?? ''));
        $deliverySnapshot = [
            'delivery_date' => $deliveryDate,
            'is_supplement' => (int)($report['is_supplement'] ?? 0),
            'delivery_method' => (string)($report['delivery_method'] ?? ''),
            'delivery_arrangement_status' => (string)($report['delivery_arrangement_status'] ?? ''),
            'delivery_customer_id' => (int)($report['delivery_customer_id'] ?? 0),
            'earliest_delivery_time' => (string)($report['earliest_delivery_time'] ?? ''),
            'delivery_arrangement_snapshot' => $report['delivery_arrangement_snapshot'] ?? null,
        ];
        $group = Db::name('fulfillment_task_group')->where('tenant_id', $tenantId)->where('report_id', $reportId)->lock(true)->find();
        if ($group) {
            $groupId = (int)$group['id'];
            Db::name('fulfillment_task_group')->where('id', $groupId)->update(array_merge($deliverySnapshot, [
                'update_time' => $now,
            ]));
        } else {
            Db::name('fulfillment_task_group')->insert(array_merge($deliverySnapshot, [
                'tenant_id' => $tenantId,
                'report_id' => $reportId,
                'status' => 'open',
                'create_time' => $now,
                'update_time' => $now,
            ]));
        }
    }

    public static function cancelReport(int $reportId): void
    {
        $groupId = (int)Db::name('fulfillment_task_group')->where('tenant_id', self::tenantId())->where('report_id', $reportId)->value('id');
        if ($groupId <= 0) {
            return;
        }
        Db::name('fulfillment_task')->where('tenant_id', self::tenantId())->where('group_id', $groupId)
            ->whereNotIn('status', self::FINISHED)->update(['status' => 'cancelled', 'update_time' => time()]);
        Db::name('fulfillment_task_group')->where('tenant_id', self::tenantId())->where('id', $groupId)
            ->update(['status' => 'cancelled', 'update_time' => time()]);
    }

    /** @return array<string,mixed>|false */
    public static function dashboard(array $params): array|false
    {
        self::clearError();
        if (!FinanceAccess::requireOperator()) {
            return false;
        }
        $deliveryDate = self::date((string)($params['delivery_date'] ?? ''));
        $overview = CustomerReportOverviewLogic::overview(['delivery_date' => $deliveryDate, 'status' => 'all'], includeGoods: false);
        if ($overview === false) {
            self::setError(CustomerReportOverviewLogic::getError());
            return false;
        }
        $negativeTodos = [];
        if (FinanceAccess::owner()) {
            $negativeResult = NegativeInventoryLogic::todos(['status' => 'open']);
            $negativeTodos = $negativeResult === false ? [] : $negativeResult['lists'];
        }
        return [
            'batch' => ['delivery_date' => $deliveryDate, 'customer_count' => $overview['summary']['customer_count']],
            'reports' => $overview['reports'],
            'printer' => ['name' => 'XP-N160II', 'paper_width_mm' => 80, 'transport' => 'bluetooth'],
            'exception_count' => count($negativeTodos), 'negative_inventory_todos' => array_slice($negativeTodos, 0, 20),
            'negative_inventory_count' => count($negativeTodos),
        ];
    }

    /** @return array<string,mixed>|null */
    public static function groupForReport(int $reportId): ?array
    {
        $group = Db::name('fulfillment_task_group')
            ->where('tenant_id', self::tenantId())
            ->where('report_id', $reportId)
            ->find();
        if (!$group) {
            return null;
        }
        $group['delivery_arrangement'] = CustomerReportDeliveryArrangementService::fromRow($group);
        return $group;
    }

    /** 以报货单版本为并发边界，仅变更仍未交付余量的当前送货安排。 @return array<string,mixed>|false */
    public static function changeDeliveryArrangement(array $params): array|false
    {
        self::clearError();
        if (!FinanceAccess::requireOperator()) {
            return false;
        }
        $reportId = (int)($params['report_id'] ?? 0);
        $version = (int)($params['version'] ?? 0);
        $reason = mb_substr(trim((string)($params['reason'] ?? '')), 0, 500);
        if ($reportId <= 0 || $version <= 0) {
            self::setError('报货单和版本不能为空');
            return false;
        }
        if ($reason === '') {
            self::setError('请填写本次送货安排变更原因');
            return false;
        }
        try {
            $deliveryDate = self::date((string)($params['delivery_date'] ?? ''));
        } catch (\Throwable) {
            self::setError('请选择正确的送货日期');
            return false;
        }

        try {
            return Db::transaction(static function () use ($params, $reportId, $version, $reason, $deliveryDate) {
                $report = Db::name('customer_report')->where('tenant_id', self::tenantId())
                    ->where('id', $reportId)->whereNull('delete_time')->lock(true)->find();
                if (!$report) {
                    self::setError('报货单不存在');
                    return false;
                }
                if ((int)$report['version'] !== $version) {
                    self::setError('报货单版本已变化，请刷新后重试');
                    return false;
                }
                if (in_array((string)$report['status'], [
                    'completed', 'cancelled', 'delivered_pending_settlement', 'partial_pending_settlement',
                    'delivery_exception_completed', 'undelivered',
                ], true)) {
                    self::setError('已完成或已取消的报货单不能变更送货安排');
                    return false;
                }
                if (!self::hasUndeliveredRemainder($reportId)) {
                    self::setError('当前没有可变更安排的未交付余量');
                    return false;
                }
                $deliveryCustomerId = (int)($report['delivery_customer_id'] ?? 0);
                if ($deliveryCustomerId <= 0) {
                    $deliveryCustomerId = (int)Db::name('customer_report_item')->where('tenant_id', self::tenantId())
                        ->where('report_id', $reportId)->whereNull('delete_time')->order('id')->value('delivery_customer_id');
                }
                $beforeArrangement = CustomerReportDeliveryArrangementService::fromRow($report);
                $normalized = CustomerReportDeliveryArrangementService::forSubmit(
                    $params,
                    $deliveryCustomerId,
                    $deliveryDate,
                    self::tenantId(),
                    $beforeArrangement
                );
                if ($normalized === false) {
                    self::setError(CustomerReportDeliveryArrangementService::getError());
                    return false;
                }
                $afterArrangement = $normalized['snapshot'];
                if (self::sameDeliveryArrangement($beforeArrangement, $afterArrangement)) {
                    self::setError('送货安排没有实际变化');
                    return false;
                }

                $now = time();
                $updated = Db::name('customer_report')->where('tenant_id', self::tenantId())->where('id', $reportId)
                    ->where('version', $version)->update(array_merge($normalized['storage'], [
                        'delivery_date' => $deliveryDate,
                        'version' => $version + 1,
                        'update_time' => $now,
                    ]));
                if ($updated !== 1) {
                    self::setError('报货单版本已变化，请刷新后重试');
                    return false;
                }
                self::syncForReport($reportId);
                $beforeAudit = [
                    'version' => $version,
                    'delivery_arrangement' => $beforeArrangement,
                ];
                $afterAudit = [
                    'version' => $version + 1,
                    'delivery_arrangement' => $afterArrangement,
                    'operator_id' => self::operatorId(),
                    'changed_time' => $now,
                ];
                AuditService::logWithinTransaction(
                    AuditService::MODULE_CUSTOMER_REPORT,
                    'delivery_arrangement_change',
                    $reportId,
                    (string)$report['sn'],
                    $beforeAudit,
                    $afterAudit,
                    $reason
                );

                $freshReport = Db::name('customer_report')->where('tenant_id', self::tenantId())->where('id', $reportId)->find();
                return [
                    'report' => [
                        'id' => $reportId,
                        'sn' => (string)$freshReport['sn'],
                        'version' => (int)$freshReport['version'],
                        'delivery_date' => (string)$freshReport['delivery_date'],
                        'delivery_arrangement' => CustomerReportDeliveryArrangementService::fromRow($freshReport),
                    ],
                    'task_group' => self::groupForReport($reportId),
                ];
            });
        } catch (\Throwable) {
            if (!self::hasError()) {
                self::setError('送货安排变更失败');
            }
            return false;
        }
    }

    public static function refreshGroupForItem(int $itemId): void
    {
        $reportId = (int)Db::name('customer_report_item')->where('tenant_id', self::tenantId())
            ->where('id', $itemId)->value('report_id');
        if ($reportId <= 0) {
            return;
        }
        $hasRemainder = self::hasUndeliveredRemainder($reportId);
        Db::name('fulfillment_task_group')->where('tenant_id', self::tenantId())
            ->where('report_id', $reportId)->where('status', '<>', 'cancelled')
            ->update(['status' => $hasRemainder ? 'open' : 'completed', 'update_time' => time()]);
    }

    private static function hasUndeliveredRemainder(int $reportId): bool
    {
        $items = Db::name('customer_report_item')->where('tenant_id', self::tenantId())
            ->where('report_id', $reportId)->whereNull('delete_time')
            ->field('order_qty,estimate_status,expected_base_qty,final_actual_weight,fulfilled_base_qty,delivery_loss_total_qty,undelivered_total_qty,fulfillment_status')
            ->lock(true)->select()->toArray();
        foreach ($items as $item) {
            if ((string)($item['fulfillment_status'] ?? '') === 'undelivered') {
                continue;
            }
            if ($item['fulfillment_status'] === 'pending' && $item['estimate_status'] === 'unknown'
                && bccomp((string)$item['order_qty'], '0', 4) > 0) {
                return true;
            }
            $finalWeight = (string)($item['final_actual_weight'] ?? '0');
            $basis = bccomp($finalWeight, '0', 4) > 0
                ? $finalWeight
                : (string)($item['expected_base_qty'] ?? '0');
            $handled = bcadd(
                (string)($item['fulfilled_base_qty'] ?? '0'),
                bcadd(
                    (string)($item['delivery_loss_total_qty'] ?? '0'),
                    (string)($item['undelivered_total_qty'] ?? '0'),
                    4
                ),
                4
            );
            if (bccomp($basis, $handled, 4) > 0) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $left @param array<string,mixed> $right */
    private static function sameDeliveryArrangement(array $left, array $right): bool
    {
        $fields = [
            'delivery_date', 'delivery_customer_id', 'source_vehicle_id', 'source_vehicle_version',
            'earliest_delivery_time', 'plate_number', 'sort_time_override',
        ];
        $canonical = static function (array $value) use ($fields): array {
            $result = [];
            foreach ($fields as $field) {
                $result[$field] = in_array($field, ['delivery_customer_id', 'source_vehicle_id', 'source_vehicle_version'], true)
                    ? (int)($value[$field] ?? 0)
                    : trim((string)($value[$field] ?? ''));
            }
            return $result;
        };
        return $canonical($left) === $canonical($right);
    }

    private static function date(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return date('Y-m-d');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException('invalid_delivery_date');
        }
        return $value;
    }

    private static function tenantId(): int
    {
        return (int)(request()->tenantId ?? 0);
    }

    private static function operatorId(): int
    {
        $userId = (int)(request()->userId ?? 0);
        return $userId > 0 ? $userId : (int)(request()->adminId ?? 0);
    }
}
