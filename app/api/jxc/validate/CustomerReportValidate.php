<?php

namespace app\api\jxc\validate;

use app\common\validate\BaseValidate;

class CustomerReportValidate extends BaseValidate
{
    protected $rule = [
        'id' => 'require|integer|gt:0',
        'version' => 'require|integer|gt:0',
        'main_customer_id' => 'require|integer|gt:0',
        'items' => 'require|array|min:1',
        'remark' => 'max:500',
        'idempotency_key' => 'require|max:96',
        'text' => 'require|max:5000',
        'name' => 'require|max:200',
        'category_id' => 'require|integer|gt:0',
        'unit_id' => 'require|integer|gt:0',
        'warehouse_id' => 'require|integer|gt:0',
        'goods_id' => 'require|integer|gt:0',
        'sku_id' => 'require|integer|gt:0',
        'page_no' => 'integer|egt:1',
        'page_size' => 'integer|between:1,100',
        'status_scope' => 'in:pending,completed,cancelled',
        'priority_delivery_date' => 'string|dateFormat:Y-m-d',
        'sn' => 'string|max:20',
        'expected_tenant_id' => 'integer|gt:0',
        'delivery_date' => 'require|dateFormat:Y-m-d',
        'delivery_arrangement' => 'array',
        'is_supplement' => 'in:0,1',
        'batch_id' => 'integer|gt:0',
        'supplement_for_report_id' => 'integer|gt:0',
        'reason' => 'require|max:255',
        'dimensions' => 'array',
        'combinations' => 'array',
        'groups' => 'require|array|min:1',
        'lines' => 'require|array|min:1',
        'rounding_amount' => 'max:20',
        'due_date' => 'max:10',
        'document_version' => 'integer|gt:0',
        'revision_reason' => 'max:1000',
        'precision_mode' => 'in:cents,integer',
        'precision_rules' => 'array',
        'precision_override_reason' => 'max:1000',
        'overdue_acknowledged' => 'in:0,1',
        'workspace_version' => 'require|integer|egt:0',
        'quantities' => 'array',
        'sales' => 'array',
        'intent' => 'in:save,save_draft,save_and_deliver',
        'delivery' => 'array',
        'notes' => 'array',
    ];

    public function sceneRecognize() { return $this->only(['text']); }
    public function sceneQuickCreateGoods() { return $this->only(['name','category_id','unit_id','dimensions','combinations']); }
    public function sceneSubmit() { return $this->only(['main_customer_id','items','remark','idempotency_key','delivery_date','delivery_arrangement','is_supplement','batch_id','supplement_for_report_id']); }
    public function sceneSubmitGrouped() { return $this->only(['idempotency_key','groups']); }
    public function sceneDetail() { return $this->only(['id']); }
    public function sceneLists() { return $this->only(['page_no','page_size','status_scope','priority_delivery_date','sn','expected_tenant_id','main_customer_id'])->remove('main_customer_id', 'require'); }
    public function sceneAvailability() { return $this->only(['warehouse_id','sku_id']); }
    public function sceneEdit() { return $this->only(['id','version','main_customer_id','items','remark']); }
    public function sceneRetry() { return $this->only(['id','version']); }
    public function sceneRetrySalesPosting() { return $this->only(['id','document_version']); }
    public function sceneSaveWorkspace() { return $this->only(['id','version','workspace_version','idempotency_key','quantities','sales','notes','intent','delivery']); }
    public function sceneSupplementSalesNotes() { return $this->only(['id','idempotency_key','notes']); }
    public function sceneCancel() { return $this->only(['id','version','reason']); }
    public function sceneSaveProcessingWeights() { return $this->only(['id','version','groups']); }
    public function sceneBatchStart() { return $this->only(['delivery_date','idempotency_key']); }
    public function sceneBatchTransition() { return $this->only(['id','version']); }
    public function sceneBatchDetail() { return $this->only(['id']); }
}
