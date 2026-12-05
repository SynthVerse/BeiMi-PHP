<?php

namespace app\api\jxc\validate;

use app\common\validate\BaseValidate;

final class FulfillmentTaskValidate extends BaseValidate
{
    protected $rule = [
        'report_id' => 'integer|gt:0',
        'report_item_id' => 'integer|gt:0',
        'processing_group_id' => 'integer|gt:0',
        'delivery_date' => 'dateFormat:Y-m-d',
        'new_expected_base_qty' => 'max:20',
        'processed_reduction_qty' => 'max:20',
        'processed_disposition' => 'in:return_to_stock,internal_loss,other',
        'other_inventory_action' => 'in:release,consume',
        'reason_code' => 'in:shortage,damage,customer_cancel',
        'reason' => 'max:500',
        'idempotency_key' => 'max:96',
        'version' => 'integer|gt:0',
        'delivery_arrangement' => 'array',
    ];

    public function sceneDashboard() { return $this->only(['delivery_date']); }
    public function sceneChangeDeliveryArrangement() { return $this->only(['report_id', 'version', 'delivery_date', 'delivery_arrangement', 'reason'])->append('report_id', 'require')->append('version', 'require')->append('delivery_date', 'require')->append('delivery_arrangement', 'require')->append('reason', 'require'); }
    public function sceneReduceItem() { return $this->only(['report_item_id', 'processing_group_id', 'new_expected_base_qty', 'processed_reduction_qty', 'processed_disposition', 'other_inventory_action', 'reason', 'idempotency_key'])->append('report_item_id', 'require'); }
    public function sceneMarkUndelivered() { return $this->only(['report_item_id', 'reason_code', 'reason', 'idempotency_key'])->append('report_item_id', 'require'); }
}
