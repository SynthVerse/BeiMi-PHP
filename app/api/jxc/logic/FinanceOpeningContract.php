<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

/** 五组、六项期初契约。已发出的凭据仍按原用途读取和结清。 */
final class FinanceOpeningContract
{
    public const TITLES = ['account'=>'手头的钱','inventory'=>'现有存货','payment'=>'付款','receipt'=>'收款','recovery'=>'旧坏账追讨'];
    public const ENTRIES = [
        'account'=>['account','',''], 'inventory'=>['inventory','',''],
        'payable'=>['payment','supplier_payable',''], 'expense_payable'=>['payment','expense_payable',''],
        'receivable'=>['receipt','',''], 'recovery'=>['recovery','',''],
    ];
    public const RETIRED_TITLES = [
        'equipment'=>'设备未付款', 'loan'=>'尚未还清的借款',
        'customer_refund'=>'应退客户款', 'supplier_refund'=>'供应商待退款',
        'expense_refund'=>'费用待退款', 'equipment_refund'=>'设备待退款',
    ];
    public const STORAGE_ENTRIES = self::ENTRIES + [
        'equipment'=>['payment','equipment',''], 'loan'=>['payment','loan',''],
        'customer_refund'=>['refund','sales','out'], 'supplier_refund'=>['refund','purchase','in'],
        'expense_refund'=>['refund','expense','in'], 'equipment_refund'=>['refund','equipment','in'],
    ];

    public static function entryType(string $semantic): string
    {
        [$category,$purpose,$direction] = self::STORAGE_ENTRIES[$semantic] ?? throw new \DomainException('该准备事项已不在当前版本范围内');
        return implode(':', array_values(array_filter([$category,$direction,$purpose], static fn($value)=>$value!=='')));
    }

    private static function semantic(string $category, array $details, string $entryType, bool $stored = false): string
    {
        if (!isset(self::TITLES[$category]) && !($stored && $category === 'refund')) { throw new \DomainException('请选择当前支持的准备分类'); }
        foreach ($stored ? self::STORAGE_ENTRIES : self::ENTRIES as $semantic => [$key,$purpose,$direction]) {
            if ($key !== $category) { continue; }
            if ($entryType !== '' ? self::entryType($semantic) === $entryType : ($purpose === ($details['purpose'] ?? '') && $direction === ($details['refund_direction'] ?? ''))) {
                if ($entryType!=='' && (isset($details['purpose']) && $details['purpose']!==$purpose || isset($details['refund_direction']) && $details['refund_direction']!==$direction)) { throw new \DomainException('分类、用途和退款方向不一致'); }
                return $semantic;
            }
        }
        throw new \DomainException($category === 'refund' ? '退款方向或用途格式不正确' : '请选择当前支持的准备事项及用途');
    }

    public static function remark(mixed $value): string
    {
        if (!is_string($value) || mb_strlen($value) > 1000) { throw new \DomainException('备注须为不超过1000字的文本'); }
        return trim($value);
    }

    public static function input(array $input): array
    {
        if (array_key_exists('remark',$input)) { $input['remark']=self::remark($input['remark']); }
        if (isset($input['form']) && is_array($input['form'])) {
            if (array_key_exists('remark',$input['form'])) { $input['form']['remark']=self::remark($input['form']['remark']); }
        }
        if (isset($input['category'])) {
            if (!is_string($input['category']) || isset($input['entry_type']) && !is_string($input['entry_type'])) { throw new \DomainException('准备分类格式不正确'); }
            $details=$input['details'] ?? $input['form']['details'] ?? [];
            if (!is_array($details)) { throw new \DomainException('用途资料格式不正确'); }
            $semantic=self::semantic($input['category'],$details,(string)($input['entry_type'] ?? ''));
            $input['category']=$semantic;
            if (isset($input['form']['category'])) { $input['form']['category']=$semantic; }
        }
        if (isset($input['categories'])) {
            if (!is_array($input['categories']) || !array_is_list($input['categories'])) { throw new \DomainException('请选择有效的准备分类'); }
            $expanded=[];
            foreach ($input['categories'] as $category) {
                if (!is_string($category) || !isset(self::TITLES[$category])) { throw new \DomainException('请选择当前支持的准备分类'); }
                foreach (self::ENTRIES as $semantic=>[$key]) { if ($key===$category) { $expanded[]=$semantic; } }
            }
            $input['categories']=array_values(array_unique($expanded));
        }
        return $input;
    }

    public static function record(array $row): array
    {
        $semantic=$row['category'] ?? $row['key'] ?? null;
        if (!is_string($semantic) || !isset(self::STORAGE_ENTRIES[$semantic])) { return $row; }
        [$category,$purpose,$direction]=self::STORAGE_ENTRIES[$semantic];
        if (isset($row['category'])) { $row['category']=$category; }
        if (isset($row['key'])) { $row['key']=$category; }
        $details=$row['details'] ?? [];
        unset($row['entry_type'],$row['details']);
        $row['entry_type']=self::entryType($semantic);
        $row['details']=$details;
        if ($purpose!=='') { $row['details']['purpose']=$purpose; }
        if ($direction!=='') { $row['details']['refund_direction']=$direction; }
        if (isset($row['candidates'])) { $row['candidates']=array_map(self::record(...),$row['candidates']); }
        if (isset($row['blocker_details'])) { $row['blocker_details']=array_map(self::record(...),$row['blocker_details']); }
        return $row;
    }

    public static function internalRecord(array $row): array
    {
        if (isset($row['category'])) { $row['category']=self::semantic($row['category'],$row['details'] ?? [],$row['entry_type'] ?? '',true); }
        if (isset($row['key'])) { $row['key']=self::semantic($row['key'],$row['details'] ?? [],$row['entry_type'] ?? '',true); }
        return $row;
    }

    private static function mapKeys(array $values, bool $out): array
    {
        $result=[];
        $keys = array_keys(self::STORAGE_ENTRIES);
        $reverse=array_flip(array_combine($keys,array_map(self::entryType(...),$keys)));
        foreach ($values as $key=>$value) {
            if ($out && isset(self::STORAGE_ENTRIES[$key])) { $key=self::entryType($key); }
            elseif (!$out && isset($reverse[$key])) { $key=$reverse[$key]; }
            $result[$key]=$value;
        }
        return $result;
    }

    public static function reviews(array $reviews, bool $out): array
    {
        $reviews=self::mapKeys($reviews,$out);
        foreach ($reviews['_editors'] ?? [] as $actor=>$drafts) { $reviews['_editors'][$actor]=self::drafts($drafts,$out); }
        if (isset($reviews['_guide'])) { $reviews['_guide']=self::guideState($reviews['_guide'],$out); }
        if (isset($reviews['_operating_baseline']['legacy_candidates'])) {
            $reviews['_operating_baseline']['legacy_candidates']=self::mapKeys($reviews['_operating_baseline']['legacy_candidates'],$out);
        }
        return $reviews;
    }

    private static function guideState(array $guide, bool $out): array
    {
        if (isset($guide['published_categories'])) { $guide['published_categories']=self::mapKeys($guide['published_categories'],$out); }
        if (!empty($guide['current_card'])) {
            $mapped=self::mapKeys([$guide['current_card']=>true],$out); $guide['current_card']=array_key_first($mapped);
        }
        return $guide;
    }

    private static function drafts(array $drafts, bool $out): array
    {
        $drafts=self::mapKeys($drafts,$out);
        foreach ($drafts as &$draft) {
            foreach (['form','base_item'] as $key) {
                if (is_array($draft[$key] ?? null) && isset($draft[$key]['category'])) { $draft[$key]=$out ? self::record($draft[$key]) : self::internalRecord($draft[$key]); }
            }
        }
        return $drafts;
    }

    private static function groups(array $rows, bool $stored = false): array
    {
        $entries = $stored ? self::STORAGE_ENTRIES : self::ENTRIES;
        $groups=[];
        foreach ($rows as $row) {
            $semantic=$row['category'] ?? $row['key'];
            if (!isset($entries[$semantic])) { continue; }
            $variant=self::record($row); $key=$entries[$semantic][0];
            $groups[$key][]=$variant;
        }
        $result=[];
        foreach ($stored ? self::TITLES + ['refund'=>'退款'] : self::TITLES as $key=>$title) {
            if (!isset($groups[$key])) { continue; }
            $variants=$groups[$key]; $base=$variants[0];
            $base['category']=$base['key']=$key; $base['title']=$title; $base['variants']=$variants;
            if (count($variants)>1) {
                unset($base['entry_type']); $base['details']=[];
                $base['count']=array_sum(array_column($variants,'count'));
                $base['candidate_count']=array_sum(array_column($variants,'candidate_count'));
                $base['candidates']=array_merge(...array_map(static fn($row)=>$row['candidates'] ?? [],$variants));
                $base['blocker_details']=array_merge(...array_map(static fn($row)=>$row['blocker_details'] ?? [],$variants));
                $states=array_map(static fn($row)=>$row['state'] ?? $row['review']['state'] ?? 'unknown',$variants);
                $base['state']=count(array_unique($states))===1 ? $states[0] : (count(array_filter($states,static fn($state)=>in_array($state,['complete','none'],true)))===count($states) ? 'complete' : 'pending_review');
                $base['choice']=null; $base['declared_has']=(bool)array_filter($variants,static fn($row)=>!empty($row['declared_has']));
                $base['total']=null; // 不同用途及退款方向不能合成一个财务余额。
            }
            $result[]=$base;
        }
        return $result;
    }

    public static function snapshot(array $snapshot, bool $out = true): array
    {
        if ($out) {
            if (isset($snapshot['categories'])) { $snapshot['categories']=self::groups($snapshot['categories'], true); }
            if (isset($snapshot['items'])) { $snapshot['items']=array_map(self::record(...),$snapshot['items']); }
            if (isset($snapshot['blocker_details'])) { $snapshot['blocker_details']=array_map(self::record(...),$snapshot['blocker_details']); }
        } else {
            $categories=[];
            foreach ($snapshot['categories'] ?? [] as $category) {
                foreach ($category['variants'] ?? [$category] as $variant) {
                    $variant=self::internalRecord($variant);
                    unset($variant['entry_type'],$variant['details']);
                    $categories[]=$variant;
                }
            }
            $snapshot['categories']=$categories;
            $snapshot['items']=array_map(self::internalRecord(...),$snapshot['items'] ?? []);
            $snapshot['blocker_details']=array_map(static fn($row)=>isset($row['category']) ? self::internalRecord($row) : $row,$snapshot['blocker_details'] ?? []);
        }
        $snapshot['guide']=self::guideState($snapshot['guide'] ?? [],$out);
        $snapshot['editor_drafts']=self::drafts($snapshot['editor_drafts'] ?? [],$out);
        $snapshot['unfinished_editor_counts']=self::mapKeys($snapshot['unfinished_editor_counts'] ?? [],$out);
        return $snapshot;
    }

    public static function publicSnapshot(array $snapshot): array
    {
        foreach (['categories', 'items', 'blocker_details'] as $key) {
            if (!isset($snapshot[$key])) { continue; }
            $snapshot[$key] = array_values(array_filter($snapshot[$key], static function (array $row): bool {
                $category = $row['category'] ?? $row['key'] ?? null;
                return $category === null || !isset(self::RETIRED_TITLES[$category]);
            }));
        }
        if (isset($snapshot['blockers'], $snapshot['blocker_details'])) {
            $snapshot['blockers'] = array_column($snapshot['blocker_details'], 'message');
        }
        foreach (['editor_drafts', 'unfinished_editor_counts'] as $key) {
            if (isset($snapshot[$key])) { $snapshot[$key] = array_intersect_key($snapshot[$key], self::ENTRIES); }
        }
        if (isset($snapshot['guide']['published_categories'])) {
            $snapshot['guide']['published_categories'] = array_intersect_key($snapshot['guide']['published_categories'], self::ENTRIES);
        }
        if (!empty($snapshot['guide']['current_card']) && !isset(self::ENTRIES[$snapshot['guide']['current_card']])) {
            $snapshot['guide']['current_card'] = null;
        }
        return self::snapshot($snapshot);
    }

    public static function guide(array $guide): array
    {
        $guide['opening']=self::publicSnapshot($guide['opening']);
        $guide['cards']=self::groups($guide['cards'] ?? []);
        $guide['current_card']=isset(self::ENTRIES[$guide['current_card'] ?? '']) ? self::entryType($guide['current_card']) : null;
        $variants=array_merge([], ...array_column($guide['cards'], 'variants'));
        $completed=count(array_filter($variants,static fn($card)=>in_array($card['state'],['complete','none'],true)));
        $total=count(self::ENTRIES);
        $guide['progress']=['completed'=>$guide['start_status']==='active' ? $total : $completed,'total'=>$total,'pending'=>$guide['start_status']==='active' ? 0 : $total-$completed];
        return $guide;
    }
}
