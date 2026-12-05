<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

/** 期初来源的对象、资料和后续处理口径，供校验和小程序共同使用。 */
final class FinanceOpeningCategory
{
    // Unicode White_Space 加 BOM；与小程序核清规则使用相同的明确字符集合。
    private const RECOVERY_BLANK_TEXT = '/^[\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]*$/u';
    private const SUBJECTS = [
        'account' => ['finance_account', 'name', '资金账户'],
        'receivable' => ['customer', 'customer_name', '主客户'],
        'payable' => ['vendor', 'supplier_name', '供应商'],
        'customer_refund' => ['customer', 'customer_name', '主客户'],
        'recovery' => ['customer', 'customer_name', '主客户'],
        'expense_payable' => ['vendor', 'supplier_name', '供应商 / 收款方'],
        'supplier_refund' => ['vendor', 'supplier_name', '供应商'],
        'expense_refund' => ['vendor', 'supplier_name', '供应商 / 退款方'],
        'equipment' => ['vendor', 'supplier_name', '设备供应商'],
        'equipment_refund' => ['vendor', 'supplier_name', '设备退款方'],
        'inventory' => ['warehouse_sku_balance', 'id', '核算仓库 / SKU'],
        'loan' => ['', '', '出借人'],
    ];
    private const ORIGINS = [
        'customer_refund' => '原退货结算或价格调整凭据',
        'recovery' => '原坏账确认凭据',
        'supplier_refund' => '原采购退货或退款确认凭据',
        'expense_refund' => '原费用及退款确认凭据',
        'expense_payable' => '原费用确认凭据',
        'equipment' => '原设备购置确认凭据',
        'equipment_refund' => '原设备退款待收凭据',
        'inventory' => '截点盘存及历史成本核对依据',
        'loan' => '原借款及已还本金核对依据',
    ];
    private const EFFECTS = [
        'account' => '承接已核实的账户余额；不新增实际收付款。',
        'receivable' => '承接客户未收欠款；不新增销售收入。',
        'payable' => '承接采购未付欠款；不新增采购、库存或费用。',
        'customer_refund' => '承接尚未退还客户的款项；不再冲减销售收入，也不重开原应收。',
        'recovery' => '只承接剩余坏账追偿备查额；不重新形成正式应收或损失。',
        'supplier_refund' => '承接供应商退款待收；后续到账结清待收，不重复冲销原采购。',
        'expense_refund' => '承接普通费用退款待收；不混入设备退款，也不重复确认费用。',
        'expense_payable' => '只承接旧费用待付款；后续付款不重复确认费用。',
        'equipment' => '只承接设备剩余付款额度；不生成普通应付或设备费用。真实退款不恢复付款额度。',
        'equipment_refund' => '只承接设备退款待收；后续实际到账时冲减到账月设备费用。',
        'inventory' => '按仓库和 SKU 承接截点已有数量与历史总成本；不增加第二次库存，不用售价估算成本。',
        'loan' => '只承接尚未归还的本金，后续还本金冲减此余额；不重复增加资金，利息另记费用。',
    ];

    public static function supported(string $category): bool { return isset(FinanceOpeningContract::ENTRIES[$category]); }
    public static function subject(string $category): array { return self::SUBJECTS[$category]; }
    public static function allowsSummary(string $category): bool
    {
        return in_array($category, ['account', 'receivable', 'payable', 'expense_payable'], true);
    }
    public static function metadata(string $category): array
    {
        $fields = [];
        if ($category === 'loan') { $fields[] = ['key' => 'counterparty', 'label' => '出借人姓名', 'type' => 'text']; }
        if (isset(self::ORIGINS[$category])) { $fields[] = ['key' => 'origin_reference', 'label' => self::ORIGINS[$category], 'type' => 'text'] + ($category === 'recovery' ? ['required' => false] : []); }
        if ($category === 'recovery') { $fields[] = ['key' => 'receivable_reference', 'label' => '原应收凭据', 'type' => 'text', 'required' => true]; }
        $descriptions = ['expense_payable' => '什么费用、所属期间', 'customer_refund' => '退款原因和对应事项', 'supplier_refund' => '对方同意退回什么款项', 'expense_refund' => '什么费用、谁同意退款', 'equipment_refund' => '什么设备、退款事项', 'recovery' => '已作坏账的事项'];
        if (isset($descriptions[$category])) { $fields[] = ['key' => 'business_description', 'label' => $descriptions[$category], 'type' => 'text', 'required' => $category === 'recovery']; }
        if (in_array($category, ['customer_refund', 'supplier_refund', 'expense_refund', 'equipment_refund'], true)) { $fields[] = ['key' => 'refund_confirmed', 'label' => '双方已确认退款义务，金额无争议', 'type' => 'acknowledgement', 'required' => false]; }
        $fields = array_merge($fields, FinanceOpeningAssets::fields($category));
        return [
            'entry_contract' => 2,
            'default_source_mode' => self::allowsSummary($category) && $category !== 'expense_payable' ? 'summary' : 'detail',
            'subject_kind' => self::SUBJECTS[$category][0] ?? '',
            'subject_label' => self::SUBJECTS[$category][2] ?? '',
            'subject_input' => $category === 'loan' ? 'text' : 'select',
            'allows_summary' => self::allowsSummary($category),
            'has_due_date' => in_array($category, ['receivable', 'payable', 'expense_payable', 'loan'], true),
            'detail_fields' => $fields, 'effect_notice' => self::EFFECTS[$category] ?? '',
            'amount_label' => match ($category) {
                'customer_refund' => '剩余应退款（元）',
                'recovery' => '剩余追偿备查额（元）', 'supplier_refund', 'expense_refund' => '剩余退款待收（元）',
                'expense_payable' => '剩余费用待付（元）', 'equipment' => '剩余可付额度（元）',
                'equipment_refund' => '剩余设备退款待收（元）', 'inventory' => '核实历史总成本（元）',
                'loan' => '尚未还清本金（元）', default => '核实金额（元）',
            },
        ];
    }

    public static function normalizeDetails(string $category, mixed $details): array
    {
        if (!is_array($details)) { throw new \DomainException('期初来源资料格式不正确'); }
        $result = [];
        foreach (self::metadata($category)['detail_fields'] as $field) {
            $value = $details[$field['key']] ?? '';
            if ($category === 'recovery' && in_array($field['key'], ['receivable_reference', 'business_description'], true) && is_string($value) && preg_match(self::RECOVERY_BLANK_TEXT, $value)) { $value = ''; }
            $result[$field['key']] = FinanceOpeningAssets::normalize($field, $value);
            if ($field['key'] === 'counterparty' && mb_strlen($result[$field['key']]) > 100) { throw new \DomainException('资金对象姓名不能超过100字'); }
        }
        return $result;
    }

    /** 为当前期初事项附上显示与建档信息。 */
    public static function visibleSnapshot(array $snapshot): array
    {
        unset($snapshot['guide']['submitted_business_basis']);
        $snapshot['categories'] = array_values(array_filter($snapshot['categories'], static fn(array $row): bool => self::supported($row['key'])));
        foreach ($snapshot['categories'] as &$category) {
            $category = array_merge($category, self::metadata($category['key']));
            $category['can_view'] = true;
            $category['can_edit'] = true;
            $category['can_create'] = $category['key'] !== 'account' || FinanceAccess::owner();
        }
        return $snapshot;
    }
}
