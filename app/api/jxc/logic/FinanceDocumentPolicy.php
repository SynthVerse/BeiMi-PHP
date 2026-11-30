<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

final class FinanceDocumentPolicy
{
    public const TYPES = [
        'capital_in' => ['title' => '经营投入', 'prepare' => '', 'confirm' => '', 'owner' => true, 'subject' => 'none', 'sources' => [], 'direction' => 'in'],
        'capital_out' => ['title' => '经营取回', 'prepare' => '', 'confirm' => '', 'owner' => true, 'subject' => 'none', 'sources' => ['capital'], 'direction' => 'out'],
        'loan_receipt' => ['title' => '借款到账', 'prepare' => '', 'confirm' => '', 'owner' => true, 'subject' => 'none', 'sources' => [], 'direction' => 'in'],
        'loan_repayment' => ['title' => '归还借款', 'prepare' => '', 'confirm' => '', 'owner' => true, 'subject' => 'none', 'sources' => ['loan'], 'direction' => 'out'],
        'supplier_advance' => ['title' => '给供应商预付款', 'prepare' => '', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => [], 'direction' => 'out'],
        'supplier_advance_allocate' => ['title' => '预付款抵货款', 'prepare' => '', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['payable'], 'direction' => 'none'],
        'supplier_advance_refund' => ['title' => '预付款退回', 'prepare' => '', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['supplier_advance'], 'direction' => 'in'],
        'inventory_count_correction_cancel' => ['title' => '撤回盘点关联反向', 'prepare' => 'finance.inventory.confirm', 'confirm' => 'finance.inventory.confirm', 'owner' => false, 'subject' => 'none', 'sources' => [], 'direction' => 'none'],
        'inventory_count_correction' => ['title' => '关联漏业务反向盘点', 'prepare' => 'finance.inventory.confirm', 'confirm' => 'finance.inventory.confirm', 'owner' => false, 'subject' => 'none', 'sources' => [], 'direction' => 'none'],
        'inventory_count_review' => ['title' => '核实原盘点差额', 'prepare' => 'finance.inventory.confirm', 'confirm' => 'finance.inventory.confirm', 'owner' => false, 'subject' => 'none', 'sources' => [], 'direction' => 'none'],
        'inventory_count' => ['title' => '盘点实盘与差异确认', 'prepare' => 'finance.inventory.count', 'confirm' => 'finance.inventory.confirm', 'owner' => false, 'subject' => 'none', 'sources' => [], 'direction' => 'none'],
        'inventory_count_start' => ['title' => '建立盘点截止快照', 'prepare' => 'finance.inventory.count', 'confirm' => 'finance.inventory.count', 'owner' => false, 'subject' => 'none', 'sources' => [], 'direction' => 'none'],
        'inventory_count_cancel' => ['title' => '取消未完成盘点', 'prepare' => 'finance.inventory.count', 'confirm' => 'finance.inventory.count', 'owner' => false, 'subject' => 'none', 'sources' => [], 'direction' => 'none'],
        'transit_reconcile' => ['title' => '月末在途资金核对', 'prepare' => 'finance.reconcile.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'account', 'sources' => [], 'direction' => 'none'],
        'cash_shortage' => ['title' => '核实现金短款损失', 'prepare' => 'finance.reconcile.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'account', 'sources' => [], 'direction' => 'none'],
        'account_reconcile' => ['title' => '账户月末核对', 'prepare' => 'finance.reconcile.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'account', 'sources' => [], 'direction' => 'none'],
        'unclaimed_receipt' => ['title' => '待认领实际到账', 'prepare' => 'finance.receipt.prepare', 'confirm' => 'finance.receipt.confirm', 'owner' => false, 'subject' => 'account', 'sources' => [], 'direction' => 'in'],
        'unclaimed_customer_claim' => ['title' => '待认领转客户收款', 'prepare' => 'finance.receipt.prepare', 'confirm' => 'finance.receipt.confirm', 'owner' => false, 'subject' => 'customer', 'sources' => ['receivable'], 'direction' => 'none'],
        'unclaimed_recovery_claim' => ['title' => '待认领转坏账收回', 'prepare' => 'finance.recovery.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'customer', 'sources' => ['recovery'], 'direction' => 'none'],
        'unclaimed_supplier_refund_claim' => ['title' => '待认领转供应商退款', 'prepare' => 'finance.refund.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['supplier_refund'], 'direction' => 'none'],
        'unclaimed_expense_refund_claim' => ['title' => '待认领转费用退款', 'prepare' => 'finance.refund.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['expense_refund'], 'direction' => 'none'],
        'unclaimed_equipment_refund_claim' => ['title' => '待认领转设备退款', 'prepare' => 'finance.equipment.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['equipment_refund'], 'direction' => 'none'],
        'account_transfer_out' => ['title' => '同门店账户实际转出', 'prepare' => 'finance.transfer.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'account', 'sources' => [], 'direction' => 'none'],
        'account_transfer_arrival' => ['title' => '同门店互转实际到账', 'prepare' => 'finance.transfer.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'account', 'sources' => [], 'direction' => 'none'],
        'account_transfer_return' => ['title' => '同门店互转实际返还', 'prepare' => 'finance.transfer.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'account', 'sources' => [], 'direction' => 'none'],
        'equipment_refund_due' => ['title' => '设备退款待收确认', 'prepare' => 'finance.equipment.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'equipment_refund_adjustment' => ['title' => '设备退款约定调整', 'prepare' => 'finance.equipment.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'equipment_purchase' => ['title' => '设备购置额度确认', 'prepare' => 'finance.equipment.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'equipment_adjustment' => ['title' => '设备调价与取消未付', 'prepare' => 'finance.equipment.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'salary_adjustment' => ['title' => '工资金额关联调整', 'prepare' => 'finance.salary.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'employee', 'sources' => [], 'direction' => 'none'],
        'salary_expense' => ['title' => '外部最终工资确认', 'prepare' => 'finance.salary.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'employee', 'sources' => [], 'direction' => 'none'],
        'employee_expense_adjustment' => ['title' => '员工垫付关联调整', 'prepare' => 'finance.reimbursement.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'employee', 'sources' => [], 'direction' => 'none'],
        'employee_expense' => ['title' => '员工实际垫付确认', 'prepare' => 'finance.reimbursement.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'employee', 'sources' => [], 'direction' => 'none'],
        'expense_recurring_correct' => ['title' => '周期费用月份关联更正', 'prepare' => 'finance.expense.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'expense_recurring_none' => ['title' => '周期费用本期不发生', 'prepare' => 'finance.expense.prepare', 'confirm' => 'finance.expense.confirm', 'owner' => false, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'expense_recurring_plan' => ['title' => '周期费用计划', 'prepare' => 'finance.expense.prepare', 'confirm' => 'finance.expense.confirm', 'owner' => false, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'expense_recurring_plan_change' => ['title' => '周期计划未来规则修改与终止', 'prepare' => 'finance.expense.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'expense_estimate_final' => ['title' => '费用暂估分项核实', 'prepare' => 'finance.expense.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'deferred_expense' => ['title' => '新待摊费用计划确认', 'prepare' => 'finance.expense.prepare', 'confirm' => 'finance.expense.confirm', 'owner' => false, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'deferred_amortization' => ['title' => '待摊费用逐月确认', 'prepare' => 'finance.expense.prepare', 'confirm' => 'finance.expense.confirm', 'owner' => false, 'subject' => 'vendor', 'sources' => ['deferred'], 'direction' => 'none'],
        'deferred_amortization_cancel' => ['title' => '误摊费用退回待核实', 'prepare' => 'finance.expense.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['deferred'], 'direction' => 'none'],
        'deferred_plan_adjustment' => ['title' => '待摊计划关联调整', 'prepare' => 'finance.expense.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['deferred'], 'direction' => 'none'],
        'expense_adjustment' => ['title' => '普通费用关联调整', 'prepare' => 'finance.expense.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'expense' => ['title' => '普通费用确认', 'prepare' => 'finance.expense.prepare', 'confirm' => 'finance.expense.confirm', 'owner' => false, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'expense_category' => ['title' => '费用二级类别维护', 'prepare' => '', 'confirm' => '', 'owner' => true, 'subject' => 'none', 'sources' => [], 'direction' => 'none'],
        'legacy_return_cost' => ['title' => '旧售退回成本核实', 'prepare' => 'finance.inventory.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'none', 'sources' => [], 'direction' => 'none'],
        'inventory_loss' => ['title' => '库内实物损耗待核实', 'prepare' => 'finance.inventory.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'none', 'sources' => [], 'direction' => 'none'],
        'inventory_loss_resolution' => ['title' => '库内损耗分次确认', 'prepare' => 'finance.inventory.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'none', 'sources' => [], 'direction' => 'none'],
        'purchase_arrival_loss' => ['title' => '到货已扣数量的异常损失确认', 'prepare' => 'finance.purchase.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'purchase_difference' => ['title' => '采购到货差复核', 'prepare' => 'finance.purchase.prepare', 'confirm' => 'finance.purchase.confirm', 'owner' => false, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'purchase_return_resolution' => ['title' => '退货争议返回与门店损失', 'prepare' => 'finance.purchase.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'purchase_return_acceptance' => ['title' => '供应商退货认可与贷项', 'prepare' => 'finance.purchase.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['payable', 'expense_payable'], 'direction' => 'none'],
        'purchase_return_actual' => ['title' => '采购实际退货', 'prepare' => 'finance.purchase.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'purchase_extra_adjustment' => ['title' => '采购附加成本关联调整', 'prepare' => 'finance.purchase.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['payable', 'expense_payable'], 'direction' => 'none'],
        'supplier_credit_allocate' => ['title' => '供应商贷项抵扣应付', 'prepare' => 'finance.payment.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['payable', 'expense_payable'], 'direction' => 'none'],
        'purchase_adjustment' => ['title' => '采购结算金额调整', 'prepare' => 'finance.purchase.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['payable', 'expense_payable'], 'direction' => 'none'],
        'purchase_extra_cost' => ['title' => '采购必要附加成本', 'prepare' => 'finance.purchase.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'purchase_arrival' => ['title' => '采购实际到货与暂估', 'prepare' => 'finance.purchase.prepare', 'confirm' => 'finance.purchase.receive', 'owner' => false, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'purchase_settlement' => ['title' => '供应商分次采购结算', 'prepare' => 'finance.purchase.prepare', 'confirm' => 'finance.purchase.confirm', 'owner' => false, 'subject' => 'vendor', 'sources' => ['payable'], 'direction' => 'none'],
        'purchase_rules' => ['title' => '采购复核与付款规则', 'prepare' => '', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => [], 'direction' => 'none'],
        'customer_return_actual' => ['title' => '客户实物退回验收', 'prepare' => 'finance.refund.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'customer', 'sources' => [], 'direction' => 'none'],
        'customer_credit_allocate' => ['title' => '客户贷项抵扣应收', 'prepare' => 'finance.refund.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'customer', 'sources' => ['receivable'], 'direction' => 'none'],
        'sales_batch' => ['title' => '交付合并与分次销售结算', 'prepare' => 'settlement.bill', 'confirm' => 'settlement.bill', 'owner' => false, 'subject' => 'customer', 'sources' => ['receivable'], 'direction' => 'none'],
        'receipt_return' => ['title' => '客户原收款退回', 'prepare' => 'finance.refund.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'customer', 'sources' => ['receivable', 'advance'], 'direction' => 'out'],
        'receivable_due' => ['title' => '调整应收付款日', 'prepare' => 'finance.receivable.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'customer', 'sources' => ['receivable'], 'direction' => 'none'],
        'payable_due' => ['title' => '调整应付付款日', 'prepare' => 'finance.payment.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['payable', 'expense_payable'], 'direction' => 'none'],
        'bad_debt' => ['title' => '确认客户坏账', 'prepare' => 'finance.receivable.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'customer', 'sources' => ['receivable'], 'direction' => 'none'],
        'recovery_termination' => ['title' => '终止坏账追偿', 'prepare' => 'finance.recovery.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'customer', 'sources' => ['recovery'], 'direction' => 'none'],
        'advance_allocate' => ['title' => '预收抵扣应收', 'prepare' => 'finance.receipt.prepare', 'confirm' => 'finance.receipt.confirm', 'owner' => false, 'subject' => 'customer', 'sources' => ['receivable'], 'direction' => 'none'],
        'repayment_allocate' => ['title'=>'将已收货款分配到单据','prepare'=>'finance.receipt.prepare','confirm'=>'finance.receipt.confirm','owner'=>false,'subject'=>'customer','sources'=>['receivable'],'direction'=>'none'],
        'receipt' => ['title' => '客户收款', 'prepare' => 'finance.receipt.prepare', 'confirm' => 'finance.receipt.confirm', 'owner' => false, 'subject' => 'customer', 'sources' => ['receivable'], 'direction' => 'in'],
        'supplier_payment' => ['title' => '供应商 / 费用付款', 'prepare' => 'finance.payment.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['payable', 'expense_payable'], 'direction' => 'out'],
        'salary_payment' => ['title' => '工资发放', 'prepare' => 'finance.salary.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'employee', 'sources' => ['salary'], 'direction' => 'out'],
        'reimbursement_payment' => ['title' => '垫付报销付款', 'prepare' => 'finance.reimbursement.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'employee', 'sources' => ['reimbursement'], 'direction' => 'out'],
        'equipment_payment' => ['title' => '设备购置付款', 'prepare' => 'finance.equipment.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['equipment'], 'direction' => 'out'],
        'customer_refund' => ['title' => '客户退款', 'prepare' => 'finance.refund.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'customer', 'sources' => ['customer_refund'], 'direction' => 'out'],
        'advance_refund' => ['title' => '预收退款', 'prepare' => 'finance.refund.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'customer', 'sources' => ['advance'], 'direction' => 'out'],
        'supplier_refund' => ['title' => '供应商退款到账', 'prepare' => 'finance.refund.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['supplier_refund'], 'direction' => 'in'],
        'expense_refund' => ['title' => '普通费用退款到账', 'prepare' => 'finance.refund.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['expense_refund'], 'direction' => 'in'],
        'equipment_refund' => ['title' => '设备退款到账', 'prepare' => 'finance.equipment.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'vendor', 'sources' => ['equipment_refund'], 'direction' => 'in'],
        'recovery_receipt' => ['title' => '坏账追偿收回', 'prepare' => 'finance.recovery.prepare', 'confirm' => '', 'owner' => true, 'subject' => 'customer', 'sources' => ['recovery'], 'direction' => 'in'],
    ];

    public static function type(string $type): array
    {
        return self::TYPES[$type] ?? throw new \DomainException('不支持的财务业务类型');
    }

    public static function employeeModuleDeferred(string $type): bool
    {
        return FinanceAccess::userIdentity() && (self::TYPES[$type]['subject'] ?? '') === 'employee';
    }

    public static function authorize(string $type, bool $confirm = false): array
    {
        $policy = self::type($type);
        if (self::employeeModuleDeferred($type)) {
            throw FinanceBusinessException::classified('本版尚未开放员工专项记账', 'FINANCE_ACTION_FORBIDDEN');
        }
        if (in_array($type, ['salary_payment', 'salary_expense', 'salary_adjustment'], true)) {
            try { FinanceAccess::require('finance.salary.view'); }
            catch (\DomainException $error) { throw FinanceBusinessException::forRead($error); }
        }
        if ($confirm) { FinanceAccess::require($policy['confirm'], $policy['owner']); }
        elseif (!FinanceAccess::has($policy['prepare']) && !($policy['confirm'] && FinanceAccess::has($policy['confirm']))) { FinanceAccess::require($policy['prepare']); }
        return $policy;
    }

    public static function read(string $type): array
    {
        try {
            if (self::employeeModuleDeferred($type)) {
                throw FinanceBusinessException::classified('本版尚未开放员工专项记账', 'FINANCE_ACTION_FORBIDDEN');
            }
            if (in_array($type, ['inventory_count_start', 'inventory_count_cancel'], true) && FinanceAccess::has('finance.inventory.confirm')) { return self::type($type); }
            if (in_array($type, ['salary_expense', 'salary_payment', 'salary_adjustment'], true)) { FinanceAccess::require('finance.salary.view'); return self::type($type); }
            if ($type === 'sales_batch' && FinanceAccess::has('settlement.view')) { return self::type($type); }
            return self::authorize($type);
        } catch (\DomainException $error) { throw FinanceBusinessException::forRead($error); }
    }
}
