<?php

namespace app\api\jxc\validate;

use app\common\validate\BaseValidate;

final class DeliveryInventoryValidate extends BaseValidate
{
    protected $rule = [
        'id' => 'integer|gt:0',
        'report_id' => 'require|integer|gt:0',
        'item_ids' => 'require|array|min:1',
        'task_id' => 'require|integer|gt:0',
        'event_type' => 'require|in:customer_handoff,vehicle_departed,third_party_driver_handoff',
        'driver_id' => 'require|integer|gt:0',
        'actual_handoff_time' => 'max:19',
        'early_delivery_reason' => 'max:500',
        'early_delivery_confirmed' => 'in:0,1',
        'items' => 'array|min:1',
        'handoff_note' => 'max:500',
        'exception_reason' => 'max:500',
        'second_confirmed' => 'in:0,1',
        'idempotency_key' => 'require|max:96',
        'action' => 'require|in:wait_inbound,record_missing_inbound,inventory_writeoff,retain,verify_cost',
        'quantity' => 'max:20',
        'amount' => 'max:20',
        'reason' => 'max:500',
        'cost_amount' => 'max:20',
        'zero_cost_confirmed' => 'in:0,1',
        'profit_treatment' => 'in:include,defer',
        'cost_origin_key' => 'max:160',
        'vendor_id' => 'integer|gt:0',
        'business_date' => 'dateFormat:Y-m-d',
        'cost_status' => 'in:confirmed,pending',
        'status' => 'in:open,closed,all',
        'attribution_id' => 'integer|gt:0',
        'include_actions' => 'in:0,1',
        'version' => 'integer|gt:0',
        'name' => 'require|max:120',
        'mobile' => 'require|max:32',
        'platform' => 'require|max:80',
        'vehicle_no' => 'max:32',
        'is_enabled' => 'in:0,1',
    ];

    public function sceneConfirmSelf() { return $this->only(['task_id', 'event_type', 'items', 'handoff_note', 'exception_reason', 'second_confirmed', 'idempotency_key']); }
    public function sceneConfirmCounterPickup() { return $this->only(['task_id', 'items', 'handoff_note', 'exception_reason', 'second_confirmed', 'idempotency_key']); }
    public function sceneConfirmCustomerVehicle() { return $this->only(['task_id', 'actual_handoff_time', 'early_delivery_reason', 'early_delivery_confirmed', 'items', 'handoff_note', 'exception_reason', 'second_confirmed', 'idempotency_key']); }
    public function sceneConfirmThirdParty() { return $this->only(['task_id', 'driver_id', 'actual_handoff_time', 'items', 'handoff_note', 'exception_reason', 'second_confirmed', 'idempotency_key']); }
    public function sceneDriverSave() { return $this->only(['id', 'version', 'name', 'mobile', 'platform', 'vehicle_no', 'is_enabled']); }
    public function sceneDriverLists() { return $this->only(['is_enabled']); }
    public function sceneDetail() { return $this->only(['id'])->append('id', 'require'); }
    public function sceneNegativeTodos() { return $this->only(['status', 'attribution_id', 'include_actions']); }
    public function sceneResolveNegative()
    {
        return $this->only(['id', 'action', 'quantity', 'amount', 'cost_amount', 'reason', 'cost_status', 'version', 'profit_treatment', 'zero_cost_confirmed', 'cost_origin_key', 'vendor_id', 'business_date', 'idempotency_key'])
            ->append('id', 'require')->append('version', 'require');
    }
}
