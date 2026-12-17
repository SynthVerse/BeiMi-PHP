<?php

namespace app\api\jxc\validate;

use app\common\validate\BaseValidate;

class SalesOrderValidate extends BaseValidate
{
    protected $rule = [
        'id' => 'require|integer|gt:0',
        'customer_id' => 'require|integer|gt:0',
        'warehouse_id' => 'require',
        'goods' => 'require|array',
        'order_sn' => 'max:64',
        'datetimesingle' => 'integer|egt:0',
        'order_money' => 'float|egt:0',
        'order_pay_money' => 'float|egt:0',
        'account_id' => 'integer|gt:0',
        'duplicate_risk_reason' => 'max:1000',
        'remarks' => 'max:500',
        'remark' => 'max:500',
        'purpose' => 'max:50',
        'purpose_type' => 'max:50',
        'idempotent_key' => 'string|max:64',
        'idempotency_key' => 'require|string|regex:/^[A-Za-z0-9._:-]{1,64}$/D',
        'amount' => [
            'require',
            'string',
            'regex' => '/^(?:(?:0\\.(?:0[1-9]|[1-9][0-9]))|(?:[1-9][0-9]{0,9}\\.[0-9]{2}))$/D',
        ],
        'start_time' => 'integer|egt:0',
        'end_time' => 'integer|egt:0',
    ];

    protected $field = [
        'id' => '销售单ID',
        'customer_id' => '客户ID',
        'warehouse_id' => '仓库ID',
        'goods' => '商品明细',
        'order_sn' => '销售单号',
        'datetimesingle' => '单据日期',
        'order_money' => '订单金额',
        'order_pay_money' => '已收金额',
        'remarks' => '备注',
        'remark' => '备注',
        'purpose' => '出库目的',
        'purpose_type' => '出库目的类型',
        'idempotency_key' => '幂等键',
        'amount' => '收款金额',
        'start_time' => '开始时间',
        'end_time' => '结束时间',
    ];

    public function scenePublish()
    {
        return $this->only([
            'customer_id',
            'warehouse_id',
            'goods', 'idempotent_key',
            'order_sn',
            'datetimesingle',
            'order_money',
            'order_pay_money', 'account_id', 'duplicate_risk_reason',
            'remarks',
            'remark',
            'purpose',
            'purpose_type',
        ]);
    }

    public function sceneEdit()
    {
        return $this->only([
            'id',
            'customer_id',
            'warehouse_id',
            'goods',
            'order_sn',
            'datetimesingle',
            'order_money',
            'order_pay_money', 'account_id', 'duplicate_risk_reason',
            'remarks',
            'remark',
            'purpose',
            'purpose_type',
        ]);
    }

    public function sceneRemove()
    {
        return $this->only(['id']);
    }

    public function sceneDetail()
    {
        return $this->only(['id']);
    }

    public function sceneStatistics()
    {
        return $this->only(['start_time', 'end_time']);
    }
}
