<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use app\common\logic\BaseLogic;

/** 把客户默认车辆冻结为报货单自己的送货安排快照。 */
final class CustomerReportDeliveryArrangementService extends BaseLogic
{
    public const REPORT_HANDOFF = 'report_handoff';

    /** @return array{storage:array<string,mixed>,snapshot:array<string,mixed>}|false */
    public static function forSubmit(
        array $params,
        int $deliveryCustomerId,
        string $deliveryDate,
        int $tenantId,
        ?array $savedArrangement = null
    ): array|false {
        self::clearError();
        $input = is_array($params['delivery_arrangement'] ?? null)
            ? $params['delivery_arrangement']
            : [];
        $sourceVehicleId = $input['source_vehicle_id'] ?? null;
        if ($sourceVehicleId !== null
            && (!(is_int($sourceVehicleId) || is_string($sourceVehicleId)) || !ctype_digit((string)$sourceVehicleId))) {
            self::setError('请选择有效的客户车辆');
            return false;
        }
        $sourceVehicleId = $sourceVehicleId === null ? null : (int)$sourceVehicleId;
        $sortTime = $input['sort_time_override'] ?? '';
        if (!is_string($sortTime) || ($sortTime !== '' && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $sortTime) !== 1)) {
            self::setError('排序时间格式应为 HH:MM');
            return false;
        }

        $snapshot = [
            'delivery_method' => self::REPORT_HANDOFF,
            'status' => 'ready',
            'delivery_date' => $deliveryDate,
            'delivery_customer_id' => $deliveryCustomerId,
            'source_vehicle_id' => 0,
            'source_vehicle_version' => 0,
            'earliest_delivery_time' => '',
            'vehicle_sort_time' => '',
            'sort_time_override' => $sortTime,
            'plate_number' => '',
            'vehicle_location' => '',
            'driver_phone' => '',
            'missing_fields' => [],
        ];

        if ($sourceVehicleId !== 0) {
            if ($savedArrangement && $sourceVehicleId === $savedArrangement['source_vehicle_id']) {
                // 只改本单时间时，保留本单已保存的车牌和车辆时间。
                foreach (['source_vehicle_id', 'source_vehicle_version', 'vehicle_sort_time', 'plate_number'] as $field) {
                    $snapshot[$field] = $savedArrangement[$field];
                }
            } else {
                $vehicle = CustomerDeliveryVehicleLogic::reportBinding($tenantId, $deliveryCustomerId, $sourceVehicleId);
                if ($sourceVehicleId !== null && !$vehicle) {
                    self::setError('所选客户候选车辆不属于本次实际收货客户');
                    return false;
                }
                if ($vehicle) {
                    $snapshot['source_vehicle_id'] = $vehicle['id'];
                    $snapshot['source_vehicle_version'] = $vehicle['version'];
                    $snapshot['vehicle_sort_time'] = $vehicle['earliest_delivery_time'];
                    $snapshot['plate_number'] = $vehicle['plate_number'];
                }
            }
        }
        $snapshot['earliest_delivery_time'] = $sortTime !== '' ? $sortTime : $snapshot['vehicle_sort_time'];

        $encoded = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            self::setError('本次送货安排无法保存');
            return false;
        }
        return [
            'storage' => [
                'delivery_method' => $snapshot['delivery_method'],
                'delivery_arrangement_status' => $snapshot['status'],
                'delivery_customer_id' => $deliveryCustomerId,
                'earliest_delivery_time' => $snapshot['earliest_delivery_time'],
                'delivery_arrangement_snapshot' => $encoded,
            ],
            'snapshot' => $snapshot,
        ];
    }

    /** @return array<string,mixed> */
    public static function fromRow(array $row): array
    {
        $method = trim((string)($row['delivery_method'] ?? ''));
        $decoded = json_decode((string)($row['delivery_arrangement_snapshot'] ?? ''), true);
        $snapshot = is_array($decoded) ? $decoded : [];
        $result = [
            'delivery_method' => $method,
            'status' => 'ready',
            'delivery_date' => (string)($row['delivery_date'] ?? ''),
            'delivery_customer_id' => (int)($row['delivery_customer_id'] ?? 0),
            'source_vehicle_id' => 0,
            'source_vehicle_version' => 0,
            'earliest_delivery_time' => (string)($row['earliest_delivery_time'] ?? ''),
            'vehicle_sort_time' => (string)($row['earliest_delivery_time'] ?? ''),
            'sort_time_override' => '',
            'plate_number' => '',
            'vehicle_location' => '',
            'driver_phone' => '',
            'missing_fields' => [],
        ];
        foreach (array_keys($result) as $field) {
            if (array_key_exists($field, $snapshot)) {
                $result[$field] = $snapshot[$field];
            }
        }
        $result['delivery_method'] = $method;
        $result['delivery_date'] = (string)($row['delivery_date'] ?? ($snapshot['delivery_date'] ?? ''));
        $result['delivery_customer_id'] = (int)($row['delivery_customer_id'] ?? ($snapshot['delivery_customer_id'] ?? 0));
        $result['earliest_delivery_time'] = (string)($row['earliest_delivery_time'] ?? ($snapshot['earliest_delivery_time'] ?? ''));
        $result['source_vehicle_id'] = (int)$result['source_vehicle_id'];
        $result['source_vehicle_version'] = (int)$result['source_vehicle_version'];

        $result['status'] = 'ready';
        $result['missing_fields'] = [];
        return $result;
    }
}
