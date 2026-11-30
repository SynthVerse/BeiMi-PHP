<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

use app\common\logic\BaseLogic;
use app\common\service\jxc\StoreMembershipService;
use think\facade\Db;

/** 财务准备边界。草稿和账户档案均不产生资金、往来、收入或库存流水。 */
final class FinanceSetupLogic extends BaseLogic
{
    public const ACCOUNT_TYPES = ['cash' => '现金', 'wechat' => '微信', 'alipay' => '支付宝', 'bank' => '银行'];

    public static function workbench(array $params = []): array|false
    {
        self::clearError();
        if (self::tenantId() <= 0) {
            self::setError('请先选择门店');
            return false;
        }
        $owner = self::isOwner();
        try { $projection = FinanceWorkbench::read($params); }
        catch (\DomainException $error) { self::setError($error->getMessage()); return false; }
        $managedReports = false;
        if ($owner) { try { $managedReports = count(FinanceManagedStoreScope::stores()) > 1; } catch (\DomainException) { $managedReports = false; } }
        $book = Db::name('finance_opening_book')->where('tenant_id', self::tenantId())->find();
        $zeroStart = $book && $book['status'] === 'active' && (json_decode($book['reviews'], true)['_guide']['mode'] ?? '') === 'zero';
        $firstBusiness = [];
        if ($zeroStart && !Db::name('finance_document')->where('tenant_id', self::tenantId())->count()) {
            foreach (['purchase_arrival' => '/sub-finance/purchase/edit', 'sales_batch' => '/sub-documents/sales/create/index', 'capital_in' => '/sub-finance/business/edit?type=capital_in', 'receipt' => '/sub-finance/business/edit?type=receipt'] as $type => $url) {
                $policy = FinanceDocumentPolicy::TYPES[$type];
                if (FinanceAccess::has($policy['prepare'])) { $firstBusiness[] = ['type' => $type, 'title' => $policy['title'], 'url' => $url]; }
            }
        }
        return [
            'first_business' => $firstBusiness,
            'tenant_id' => self::tenantId(),
            'operator_id' => self::operatorId(), 'actor_type' => self::actor()['type'],
            'reports' => array_values(array_filter(array_map(static fn(string $key, string $name): array => ['key' => $key, 'name' => $name, 'can_view' => FinanceAccess::has('finance.report.' . $key . '.view'), 'can_export' => FinanceAccess::has('finance.report.' . $key . '.export')], array_keys(FinanceReports::TYPES), array_values(FinanceReports::TYPES)), static fn(array $row): bool => $row['can_view'])),
            'capabilities' => [
                'close_month' => $owner,
                'manage_accounts' => $owner,
                'confirm_opening' => $owner,
                'view_opening_salary' => self::salaryAccess()['view'],
                'prepare_opening_salary' => self::salaryAccess()['prepare'],
                'prepare_opening' => $owner || (self::isUserIdentity() && WorkforceLogic::hasPermission('finance.opening.prepare')),
                'view_settlement' => $owner || (self::isUserIdentity() && WorkforceLogic::hasPermission('settlement.view')),
                'managed_reports' => $managedReports,
            ],
        ] + $projection;
    }

    public static function preparation(): array|false
    {
        if (!self::authorize(false)) {
            return false;
        }
        // 与保存共用门店草稿锁，避免旧内容搭配另一次保存的操作人信息。
        return Db::transaction(static fn(): array => self::preparationResult(self::preparationRow(true)));
    }

    /** 所有门店成员可读取准入摘要；无准备权限者不能读取余额、工资或期初候选。 */
    public static function openingGuide(): array|false
    {
        self::clearError();
        if (self::tenantId() <= 0 || self::operatorId() <= 0) { self::setError('请先登录并选择门店'); return false; }
        try {
            return Db::transaction(static function (): array {
                Db::name('finance_preparation')->duplicate(['tenant_id'])->insert(['tenant_id' => self::tenantId()]);
                self::preparationRow(true);
                return self::guideResult((new FinanceOpeningService(self::tenantId(), self::actor()))->snapshot());
            });
        } catch (\DomainException $error) { self::setError($error->getMessage()); return false; }
    }

    public static function startOpening(array $params): array|false
    {
        if (!self::authorize(false)) { return false; }
        if (($params['mode'] ?? '') === 'zero' && !self::isOwner()) { self::setError('仅门店最高权限人员可从零启用财务'); return false; }
        return self::guideAction('start', $params);
    }

    public static function saveGuideCard(array $params): array|false
    {
        if (!self::authorize(false)) { return false; }
        return self::guideAction('guide_card', $params);
    }

    public static function startOperating(array $params): array|false
    {
        if (!self::authorize(true)) { return false; }
        return self::guideAction('operate', $params);
    }

    public static function customerOpeningPreview(array $params): array|false
    {
        if (!self::authorize(false)) { return false; }
        try { return Db::transaction(static fn() => FinanceCustomerOpening::preview(self::tenantId(), $params)); }
        catch (\DomainException $error) { self::setError($error->getMessage()); return false; }
    }

    public static function customerOpeningConfirm(array $params): array|false
    {
        if (!self::authorize(true)) { return false; }
        $data = $params;
        unset($data['expected_tenant_id'], $data['expected_version'], $data['idempotency_key']);
        try { return self::mutate('opening.customer.confirm', $params, $data, static fn(int $version) => FinanceCustomerOpening::confirm(self::tenantId(), self::actor(), $data, $version)); }
        catch (\DomainException $error) { self::setError($error->getMessage()); return false; }
    }

    /** 仅保存事项说明；结论、核清依据、未完成输入与引导位置均由原操作负责。 */
    public static function saveGuideEvidence(array $params): array|false
    {
        if (!self::authorize(false)) { return false; }
        try {
            if (!array_key_exists('evidence', $params)) { throw new \DomainException('请提供事项说明，清空时请传空字符串'); }
            $data = ['category' => self::text($params['category'] ?? '', 32), 'evidence' => self::text($params['evidence'], 1000)];
            if (!isset(FinanceOpeningGuide::CARDS[$data['category']])) { throw new \DomainException('请选择有效的准备事项'); }
            $result = self::mutate('opening.guide_evidence', $params, $data, static function (int $version) use ($data): array {
                $book = Db::name('finance_opening_book')->where('tenant_id', self::tenantId())->lock(true)->find();
                if (!$book) { throw new \DomainException('请先选择接续已有经营并保存启用日期'); }
                if ((int)$book['version'] !== $version) { throw new \DomainException('期初资料已更新，请重新加载后核对'); }
                if ($book['status'] === 'active') { throw new \DomainException('期初已确认，不允许覆盖或删除历史'); }
                if ($book['status'] !== 'draft') { throw new \DomainException('期初正在等待确认，请先退回草稿再修改'); }
                $reviews = json_decode($book['reviews'], true, 512, JSON_THROW_ON_ERROR);
                if (($reviews['_guide']['mode'] ?? '') !== 'carryover') { throw new \DomainException('请先选择接续已有经营并保存启用日期'); }
                if (!empty($reviews['_guide']['published_categories'][$data['category']])) { throw new \DomainException('这项期初核对依据已经正式确认，不能覆盖'); }
                $service = new FinanceOpeningService(self::tenantId(), self::actor());
                $before = $service->snapshot();
                $reviews[$data['category']] = array_merge($reviews[$data['category']] ?? ['state' => 'unknown'], ['evidence' => $data['evidence']]);
                Db::name('finance_opening_book')->where('tenant_id', self::tenantId())->update([
                    'reviews' => self::json($reviews), 'version' => $version + 1,
                    'last_modified_by' => self::json(self::actor()), 'update_time' => time(),
                ]);
                return [$before, $service->snapshot()];
            }, static fn(?array $existing) => self::authorizeOpeningSalary('guide_evidence', $data, $existing));
            return self::guideResult($result);
        } catch (\DomainException $error) {
            self::setError(self::salaryAccess()['view'] ? $error->getMessage() : FinanceOpeningCategory::restrictedError($error->getMessage()));
            return false;
        }
    }

    private static function guideAction(string $action, array $params): array|false
    {
        try {
            $data = $params;
            unset($data['expected_tenant_id'], $data['expected_version'], $data['idempotency_key']);
            $result = self::mutate('opening.' . $action, $params, $data,
                static fn(int $version): array => (new FinanceOpeningService(self::tenantId(), self::actor()))->execute($action, $data, $version),
                static fn(?array $existing) => self::authorizeOpeningSalary($action, $data, $existing));
            return self::guideResult($result);
        } catch (\DomainException $error) {
            self::setError(self::salaryAccess()['view'] ? $error->getMessage() : FinanceOpeningCategory::restrictedError($error->getMessage()));
            return false;
        }
    }

    private static function guideResult(array $opening): array
    {
        $owner = self::isOwner();
        $prepare = $owner || (self::isUserIdentity() && WorkforceLogic::hasPermission('finance.opening.prepare'));
        $mode = $opening['guide']['mode'] ?? ($opening['status'] === 'active' ? 'carryover' : null);
        $guide = new FinanceOpeningGuide(self::tenantId());
        $total = count(FinanceOpeningGuide::CARDS) - (self::isUserIdentity() ? 2 : 0);
        $result = ['tenant_id' => self::tenantId(), 'operator_id' => self::operatorId(), 'actor_type' => self::actor()['type'], 'mode' => $mode,
            'operating_started' => $opening['status'] === 'active' || !empty($opening['guide']['operating_started_at']),
            'operating_date' => $opening['status'] === 'active' || !empty($opening['guide']['operating_started_at']) ? $opening['activation_date'] : null,
            'legacy_operating_allowed' => $opening['status'] !== 'active' && $guide->legacyOperatingAllowed(),
            'activation_available' => $opening['activation_available'],
            'capabilities' => ['prepare_opening' => $prepare, 'confirm_opening' => $owner],
            'cards' => [], 'current_card' => null, 'progress' => ['completed' => 0, 'total' => $total, 'pending' => $total]];
        $summary = array_intersect_key($opening, array_flip(['tenant_id', 'status', 'version', 'activation_date', 'activation_available', 'confirmed_at']));
        if (!$prepare) {
            return $result + ['start_status' => $opening['status'] === 'active' ? 'active' : 'waiting_owner', 'opening' => $summary, 'preparation' => null];
        }
        $result['preparation'] = self::preparationResult(self::preparationRow());
        $result['removed_account_ids'] = FinanceAccountLifecycle::removedIds(self::tenantId());
        $result['opening'] = FinanceOpeningCategory::visibleSnapshot($opening, self::salaryAccess());
        if ($opening['status'] === 'active') { $result['start_status'] = 'active'; $result['progress'] = ['completed' => $total, 'total' => $total, 'pending' => 0]; return $result; }
        $conflicts = $mode === 'carryover' ? [] : $guide->zeroConflicts();
        if ($opening['status'] === 'pending') { $result['start_status'] = 'pending_confirm'; }
        elseif ($mode === 'carryover') { $result['start_status'] = 'reviewing'; }
        else { $result['start_status'] = $result['legacy_operating_allowed'] ? 'legacy_transition' : 'choose_mode'; }
        $result['zero_conflicts'] = $conflicts;
        if ($mode !== 'carryover') { return $result; }
        $cards = $guide->cards($opening, self::salaryAccess());
        $result['cards'] = $cards;
        $completed = count(array_filter($cards, static fn(array $card): bool => in_array($card['state'], ['none', 'complete'], true)));
        $result['progress'] = ['completed' => $completed, 'total' => count($cards), 'pending' => count($cards) - $completed];
        $preferred = $opening['guide']['current_card'] ?? null;
        $states = array_column($cards, 'state', 'key');
        if ($preferred && isset($states[$preferred]) && !in_array($states[$preferred], ['none', 'complete', 'pending_supplement', 'restricted'], true)) { $result['current_card'] = $preferred; }
        else {
            foreach ($cards as $card) { if (!in_array($card['state'], ['none', 'complete', 'pending_supplement', 'restricted'], true)) { $result['current_card'] = $card['key']; break; } }
            if (!$result['current_card']) { foreach ($cards as $card) { if (!in_array($card['state'], ['none', 'complete'], true)) { $result['current_card'] = $card['key']; break; } } }
        }
        return $result;
    }

    public static function accounts(): array|false
    {
        if (!self::authorize(true)) {
            return false;
        }
        return Db::transaction(static function (): array {
            $lifecycle = new FinanceAccountLifecycle(self::tenantId());
            return ['tenant_id' => self::tenantId(), 'types' => self::ACCOUNT_TYPES, 'opening_version' => $lifecycle->openingVersion(),
                'lists' => array_map(static fn(array $row): array => $lifecycle->project($row), Db::name('finance_account')->where('tenant_id', self::tenantId())
                    ->field('id,name,account_type,is_enabled,version')->order('id')->select()->toArray())];
        });
    }

    public static function savePreparation(array $params): array|false
    {
        if (!self::authorize(false)) {
            return false;
        }
        try {
            $date = self::text($params['activation_date'] ?? '', 10);
            if ($date !== '') {
                $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                if (!$parsed || $parsed->format('Y-m-d') !== $date || $date < '2000-01-01' || $date > '2099-12-31') {
                    throw new \DomainException('请选择有效的财务启用日期');
                }
            }
            $data = [
                'activation_date' => $date ?: null,
                'inventory_cost_reviewed' => self::flag($params['inventory_cost_reviewed'] ?? 0),
                'legacy_settlement_reviewed' => self::flag($params['legacy_settlement_reviewed'] ?? 0),
                'excluded_business_reviewed' => self::flag($params['excluded_business_reviewed'] ?? 0),
                'notes' => self::text($params['notes'] ?? '', 1000),
            ];
            return self::mutate('preparation.save', $params, $data, static function (int $version) use ($data): array {
                $before = self::preparationRow();
                if ((int)$before['version'] !== $version) {
                    throw new \DomainException('准备资料已更新，请重新加载后再保存');
                }
                $row = array_merge($before, $data, [
                    'version' => $version + 1, 'operator_id' => self::operatorId(), 'update_time' => time(),
                ]);
                if ($before['activation_date'] !== $row['activation_date']) {
                    (new FinanceOpeningService(self::tenantId(), self::actor()))->invalidateCutoff();
                    if ($before['activation_date']) {
                        foreach (['inventory_cost_reviewed', 'legacy_settlement_reviewed', 'excluded_business_reviewed'] as $flag) { $row[$flag] = 0; }
                    }
                }
                Db::name('finance_preparation')->where('tenant_id', self::tenantId())->update($row);
                return [$before, self::preparationResult($row, [
                    'id' => self::operatorId(),
                    'type' => self::isUserIdentity() ? 'user' : 'tenant_admin',
                    'name' => (string)(request()->adminInfo['name'] ?? '') ?: '操作人 #' . self::operatorId(),
                ])];
            });
        } catch (\DomainException $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function saveAccount(array $params): array|false
    {
        if (!self::authorize(true)) {
            return false;
        }
        try {
            $id = self::integer($params['id'] ?? 0);
            $name = self::text($params['name'] ?? '', 60);
            $type = self::text($params['account_type'] ?? '', 20);
            if ($name === '' || !isset(self::ACCOUNT_TYPES[$type])) {
                throw new \DomainException('请填写账户名称并选择账户类型');
            }
            $data = ['id' => $id, 'name' => $name, 'account_type' => $type, 'is_enabled' => self::flag($params['is_enabled'] ?? 1)];
            return self::mutate('account.save', $params, $data, static function (int $version) use ($data, $id): array {
                $before = $id > 0 ? Db::name('finance_account')->where('tenant_id', self::tenantId())->where('id', $id)->find() : [];
                if ($id > 0 && !$before) {
                    throw new \DomainException('资金账户不存在或不属于当前门店');
                }
                if ((int)($before['version'] ?? 0) !== $version) {
                    throw new \DomainException('账户已更新，请重新加载后再保存');
                }
                if ($before && $before['account_type'] !== $data['account_type']) {
                    throw new \DomainException('已有账户不能更换类型，请另建账户');
                }
                $duplicate = Db::name('finance_account')->where('tenant_id', self::tenantId())->where('name', $data['name'])->where('id', '<>', $id)->find();
                if ($duplicate) {
                    throw new \DomainException('当前门店已有同名账户，请使用不同名称');
                }
                $row = array_merge($data, ['tenant_id' => self::tenantId(), 'version' => $version + 1, 'update_time' => time()]);
                unset($row['id']);
                if ($id > 0) {
                    Db::name('finance_account')->where('tenant_id', self::tenantId())->where('id', $id)->update($row);
                } else {
                    $row['create_time'] = time();
                    $row['id'] = Db::name('finance_account')->insertGetId($row);
                }
                $row['id'] = $row['id'] ?? $id;
                return [$before ?: [], $row];
            });
        } catch (\DomainException $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function removeAccount(array $params): array|false
    {
        if (!self::authorize(true)) { return false; }
        try {
            $data = ['id' => self::integer($params['id'] ?? 0), 'remove_opening_draft' => self::flag($params['remove_opening_draft'] ?? 0),
                'expected_opening_version' => array_key_exists('expected_opening_version', $params) ? self::integer($params['expected_opening_version']) : null];
            return self::mutate('account.remove', $params, $data, static function (int $version) use ($data): array {
                $before = Db::name('finance_account')->where('tenant_id', self::tenantId())->where('id', $data['id'])->lock(true)->find();
                if (!$before) { throw new \DomainException('资金账户不存在或不属于当前门店'); }
                if ((int)$before['version'] !== $version) { throw new \DomainException('账户已更新，请重新加载后再删除'); }
                $result = (new FinanceAccountLifecycle(self::tenantId()))->remove($before, (bool)$data['remove_opening_draft'], $data['expected_opening_version'], self::actor());
                return [$before, $result];
            });
        } catch (\DomainException $error) { self::setError($error->getMessage()); return false; }
    }

    public static function opening(array $params = [], bool $subjects = false): array|false
    {
        if (!self::authorize(false)) { return false; }
        try {
            return Db::transaction(static function () use ($params, $subjects): array {
                Db::name('finance_preparation')->duplicate(['tenant_id'])->insert(['tenant_id' => self::tenantId()]);
                self::preparationRow(true);
                $service = new FinanceOpeningService(self::tenantId(), self::actor());
                $access = self::salaryAccess();
                if ($subjects) {
                    if (is_string($params['category'] ?? null) && trim($params['category']) === 'salary' && !$access['view']) {
                        throw new \DomainException('没有工资明细查看权限');
                    }
                    return $service->subjects($params);
                }
                return FinanceOpeningCategory::visibleSnapshot($service->snapshot(), $access);
            });
        } catch (\DomainException $e) { self::setError($e->getMessage()); return false; }
    }

    public static function openingAction(string $action, array $params): array|false
    {
        if (!self::authorize(false)) { return false; }
        if ($action === 'confirm' && !self::isOwner()) {
            self::setError('仅门店最高权限人员可最终确认期初'); return false;
        }
        try {
            $data = $params;
            unset($data['expected_tenant_id'], $data['expected_version'], $data['idempotency_key']);
            $result = self::mutate('opening.' . $action, $params, $data, static function (int $version) use ($action, $data): array {
                return (new FinanceOpeningService(self::tenantId(), self::actor()))->execute($action, $data, $version);
            }, static fn(?array $existing) => self::authorizeOpeningSalary($action, $data, $existing));
            return FinanceOpeningCategory::visibleSnapshot($result, self::salaryAccess());
        } catch (\DomainException $e) {
            self::setError(self::salaryAccess()['view'] ? $e->getMessage() : FinanceOpeningCategory::restrictedError($e->getMessage()));
            return false;
        }
    }

    private static function salaryAccess(): array
    {
        $owner = self::isOwner();
        $view = $owner || (self::isUserIdentity() && WorkforceLogic::hasPermission('finance.salary.view'));
        return ['view' => $view, 'prepare' => $owner || ($view && self::isUserIdentity() && WorkforceLogic::hasPermission('finance.opening.salary.prepare'))];
    }

    /** 在门店锁内校验原对象和旧幂等操作；不能用伪造类别或权限撤销后的重放绕过工资权限。 */
    private static function authorizeOpeningSalary(string $action, array $data, ?array $existing): void
    {
        if ($action === 'guide_card' && is_array($data['categories'] ?? null)) {
            foreach ($data['categories'] as $category) {
                self::authorizeOpeningSalary($action, ['category' => $category], $existing);
            }
        }
        if (!in_array($action, ['item', 'editor', 'remove', 'review', 'guide_card', 'guide_evidence'], true)) { return; }
        $category = is_string($data['category'] ?? null) ? trim($data['category']) : '';
        if (self::isUserIdentity() && FinanceOpeningCategory::isEmployeeCategory($category)) {
            throw new \DomainException('本版尚未开放员工专项期初');
        }
        $salary = $category === 'salary';
        if (in_array($action, ['item', 'remove'], true)) {
            $id = self::integer($data['id'] ?? 0);
            if ($id > 0) {
                $stored = (string)Db::name('finance_opening_item')->where('tenant_id', self::tenantId())->where('id', $id)->value('category');
                if (self::isUserIdentity() && FinanceOpeningCategory::isEmployeeCategory($stored)) {
                    throw new \DomainException('本版尚未开放员工专项期初');
                }
                $salary = $salary || $stored === 'salary';
                if ($existing) {
                    $before = json_decode($existing['before_data'], true, 512, JSON_THROW_ON_ERROR);
                    foreach ($before['items'] ?? [] as $item) {
                        if ((int)$item['id'] !== $id) { continue; }
                        if (self::isUserIdentity() && FinanceOpeningCategory::isEmployeeCategory($item['category'])) {
                            throw new \DomainException('本版尚未开放员工专项期初');
                        }
                        $salary = $salary || $item['category'] === 'salary';
                        break;
                    }
                }
            }
        }
        if ($salary && !self::salaryAccess()['prepare']) { throw new \DomainException('需要工资明细查看及期初工资准备权限'); }
    }

    private static function actor(): array
    {
        return ['id' => self::operatorId(), 'type' => self::isUserIdentity() ? 'user' : 'tenant_admin',
            'name' => (string)(request()->adminInfo['name'] ?? '') ?: '操作人 #' . self::operatorId()];
    }

    /** 同一门店串行修改准备资料；幂等结果与档案修改在同一个事务内提交。 */
    private static function mutate(string $action, array $params, array $data, callable $write, ?callable $authorize = null): array
    {
        if (self::integer($params['expected_tenant_id'] ?? 0) !== self::tenantId()) {
            throw new \DomainException('当前门店已变化，请返回后重新进入');
        }
        $version = self::integer($params['expected_version'] ?? null);
        $key = self::text($params['idempotency_key'] ?? '', 96);
        if (!preg_match('/^[a-zA-Z0-9_-]{16,96}$/D', $key)) {
            throw new \DomainException('提交标识无效，请重新进入页面');
        }
        $fingerprint = hash('sha256', self::json([$action, $data, $version, self::operatorId(), self::isUserIdentity()]));
        return Db::transaction(static function () use ($action, $version, $key, $fingerprint, $write, $authorize): array {
            // 唯一主键行同时解决首次创建竞争；不依赖不存在的行上的间隙锁。
            Db::name('finance_preparation')->duplicate(['tenant_id'])->insert(['tenant_id' => self::tenantId()]);
            Db::name('finance_preparation')->where('tenant_id', self::tenantId())->lock(true)->find();
            $existing = Db::name('finance_setup_action')->where('tenant_id', self::tenantId())->where('idempotency_key', $key)->find();
            if ($authorize) { $authorize($existing); }
            if ($existing) {
                if (!hash_equals($existing['fingerprint'], $fingerprint)) {
                    throw new \DomainException('同一提交标识不能用于不同内容');
                }
                return json_decode($existing['result_data'], true, 512, JSON_THROW_ON_ERROR);
            }
            if ($action === 'preparation.save') {
                $book = Db::name('finance_opening_book')->where('tenant_id', self::tenantId())->find();
                $status = $book['status'] ?? null;
                if (!empty(json_decode($book['reviews'] ?? '{}', true)['_guide']['operating_started_at'])) { throw new \DomainException('已经开始经营，起始日期不能更换'); }
                if ($status === 'active') { throw new \DomainException('财务已启用，不能覆盖启用日期和期初准备历史'); }
                if ($status === 'pending') { throw new \DomainException('期初正在等待确认，请先退回草稿再修改'); }
            }
            [$before, $result] = $write($version);
            Db::name('finance_setup_action')->insert([
                'tenant_id' => self::tenantId(), 'idempotency_key' => $key, 'fingerprint' => $fingerprint,
                'action_type' => $action, 'operator_id' => self::operatorId(), 'before_data' => self::json($before),
                'result_data' => self::json($result), 'create_time' => time(),
            ]);
            return $result;
        });
    }

    private static function preparationRow(bool $lock = false): array
    {
        return Db::name('finance_preparation')->where('tenant_id', self::tenantId())->lock($lock)->find() ?: [
            'tenant_id' => self::tenantId(), 'activation_date' => null, 'version' => 0,
            'inventory_cost_reviewed' => 0, 'legacy_settlement_reviewed' => 0, 'excluded_business_reviewed' => 0,
            'notes' => '', 'operator_id' => 0, 'update_time' => 0,
        ];
    }

    private static function preparationResult(array $row, ?array $actor = null): array
    {
        $actions = Db::name('finance_setup_action')->where('tenant_id', self::tenantId())->where('action_type', 'preparation.save');
        $first = (int)$row['version'] > 0 ? (clone $actions)->order('id')->find() : null;
        $last = (int)$row['version'] > 0 ? (clone $actions)->order('id', 'desc')->find() : null;
        $firstResult = $first ? json_decode($first['result_data'], true, 512, JSON_THROW_ON_ERROR) : [];
        $lastResult = $last ? json_decode($last['result_data'], true, 512, JSON_THROW_ON_ERROR) : [];
        $row['created_by'] = $firstResult['created_by'] ?? ($first ? ['id' => (int)$first['operator_id'], 'name' => '操作人 #' . $first['operator_id']] : $actor);
        $row['created_time'] = (int)($first['create_time'] ?? ($actor ? $row['update_time'] : 0));
        $row['last_modified_by'] = $actor ?? ($lastResult['last_modified_by'] ?? ($last ? ['id' => (int)$last['operator_id'], 'name' => '操作人 #' . $last['operator_id']] : null));
        $row['status'] = Db::name('finance_opening_book')->where('tenant_id', self::tenantId())->value('status') ?: 'draft';
        $row['cutoff_date'] = $row['activation_date']
            ? (new \DateTimeImmutable($row['activation_date']))->modify('-1 day')->format('Y-m-d') : null;
        $row['notice'] = $row['status'] === 'active' ? '财务已启用，期初历史只读。' : '准备声明不能替代逐项期初凭据与迁移验收，请进入期初明细完成核对。';
        return $row;
    }

    private static function authorize(bool $ownerOnly): bool
    {
        self::clearError();
        if (self::tenantId() <= 0 || self::operatorId() <= 0) {
            self::setError('请先登录并选择门店');
            return false;
        }
        if (self::isOwner() || (!$ownerOnly && self::isUserIdentity() && WorkforceLogic::hasPermission('finance.opening.prepare'))) {
            return true;
        }
        self::setError($ownerOnly ? '仅门店最高权限人员可管理资金账户' : '没有财务期初准备权限');
        return false;
    }

    private static function isOwner(): bool
    {
        if (self::isUserIdentity()) {
            return StoreMembershipService::isTenantAdmin(self::operatorId(), self::tenantId());
        }
        $info = (array)(request()->adminInfo ?? []);
        return (int)($info['root'] ?? 0) === 1 && (int)($info['tenant_id'] ?? 0) === self::tenantId();
    }

    private static function integer(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', (string)$value)) {
            throw new \DomainException('版本或标识参数不正确，请重新加载');
        }
        return (int)$value;
    }

    private static function flag(mixed $value): int
    {
        if (!in_array($value, [0, 1, '0', '1', false, true], true)) {
            throw new \DomainException('勾选状态无效');
        }
        return (int)$value;
    }

    private static function text(mixed $value, int $max): string
    {
        if (!is_string($value) || mb_strlen(trim($value)) > $max) {
            throw new \DomainException('填写内容格式错误或超过长度限制');
        }
        return trim($value);
    }

    private static function tenantId(): int { return (int)(request()->tenantId ?? 0); }
    private static function isUserIdentity(): bool { return (bool)(request()->jxcFromUserToken ?? false); }
    private static function operatorId(): int { return (int)(request()->userId ?? request()->adminId ?? 0); }
    private static function json(array $data): string { return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); }
}
