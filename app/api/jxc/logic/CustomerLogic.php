<?php

namespace app\api\jxc\logic;

use app\common\logic\BaseLogic;
use app\common\model\jxc\Customer;
use app\common\model\jxc\SalesOrder;
use app\common\model\jxc\SalesReturnOrder;
use app\common\model\jxc\OrderGoods;
use app\common\model\jxc\ReceivableFlow;
use app\common\service\jxc\CustomerNameGuard;
use think\facade\Db;
use think\facade\Log;
use app\api\jxc\exception\BusinessException;

class CustomerLogic extends BaseLogic
{
    public static function add(array $params): array|false
    {
        self::clearError();
        try {
            $params = self::validateCreation($params);
            if (!isset($params['children']) && !array_key_exists('idempotency_key', $params) && empty($params['history_records'])) {
                return Db::transaction(static fn(): array => self::createRecord($params));
            }
            return MasterCreationReceipt::run('customer', $params, static function () use ($params): array {
                $history = MasterCreationHistory::lock($params);
                $result = self::createRecord($params);
                return MasterCreationHistory::save('receivable', $result, $history, $params['idempotency_key']);
            });
        } catch (\DomainException | BusinessException $error) {
            self::setError($error->getMessage());
            return false;
        }
    }

    private static function validateCreation(array $params): array
    {
        $joint = array_key_exists('children', $params);
        $params['customer_name'] = self::validName($params['customer_name'] ?? null, 'customer_name', $joint ? 20 : 100);
        if ($joint) {
            if (!is_array($params['children']) || !array_is_list($params['children']) || count($params['children']) > 50) {
                self::rejectField('children', '请提供子客户列表，一次最多添加 50 个子客户');
            }
            if (!isset($params['expected_tenant_id'])) {
                throw new \DomainException('请确认当前门店后再保存');
            }
            if ((int)($params['parent_id'] ?? 0) !== 0 || self::normalizeCustomerType((string)($params['customer_type'] ?? '')) === 'store') {
                self::rejectField('children', '子客户不能再添加下级客户');
            }
            if ($params['children'] && self::normalizeDisabled($params['status'] ?? $params['is_disabled'] ?? 0)) {
                self::rejectField('children', '停用客户不可绑定子客户，请先启用');
            }
            $names = [$params['customer_name'] => '主客户'];
            foreach ($params['children'] as $index => $row) {
                $field = "children.$index.customer_name";
                if (!is_array($row) || array_keys($row) !== ['customer_name']) {
                    self::rejectField($field, '子客户只需填写客户名称');
                }
                $name = self::validName($row['customer_name'], $field, 20);
                if (isset($names[$name])) {
                    self::rejectField($field, '名称与' . $names[$name] . '重复，请修改');
                }
                $names[$name] = '第 ' . ($index + 1) . ' 个子客户';
                $params['children'][$index]['customer_name'] = $name;
            }
        }
        $params = self::normalizeCustomerTypeParams($params);
        if ($params === false) {
            throw new \DomainException(self::getError());
        }
        return $params;
    }

    private static function validName(mixed $value, string $field, int $limit): string
    {
        $name = is_string($value) ? preg_replace('/^\s+|\s+$/u', '', $value) : '';
        if ($name === '') {
            self::rejectField($field, '请输入客户名称');
        }
        if (mb_strlen($name) > $limit) {
            self::rejectField($field, "客户名称不能超过 {$limit} 个字");
        }
        return $name;
    }

    private static function rejectField(string $field, string $message): never
    {
        self::setReturnData(['field_errors' => [$field => $message]]);
        throw new \DomainException($message);
    }

    /** 整组使用调用方的事务，子客户按原输入序号报错，成功后只读取一次完整详情。 */
    private static function createRecord(array $params): array
    {
        $tenantId = self::tenantId();
        CustomerNameGuard::lockTenant($tenantId);
        $saveData = self::buildSaveData($params);
        if ($saveData['parent_id'] > 0) {
            $parent = Customer::where('id', $saveData['parent_id'])
                ->where('tenant_id', $tenantId)
                ->lock(true)
                ->findOrEmpty();
            if ($parent->isEmpty() || (int)$parent->parent_id > 0) {
                throw new \DomainException('所属客户不存在');
            }
            if ((int)$parent->is_disabled === 1) {
                throw new \DomainException('停用客户不可绑定子客户，请先启用');
            }
            $saveData['is_store'] = 1;
        }

        $children = $params['children'] ?? [];
        $id = self::insertCustomer($saveData + ['children_count' => count($children)], 'customer_name');
        foreach ($children as $index => $row) {
            $child = self::buildSaveData(['customer_name' => $row['customer_name'], 'parent_id' => $id]);
            $child['is_store'] = 1;
            self::insertCustomer($child, "children.$index.customer_name");
        }
        if ($saveData['parent_id'] > 0) {
            self::refreshChildrenCount($saveData['parent_id']);
        }
        return self::detail(['id' => $id]);
    }

    private static function insertCustomer(array $data, string $field): int
    {
        $tenantId = self::tenantId();
        if (CustomerNameGuard::exists($tenantId, $data['customer_name'])) {
            self::rejectField($field, '当前门店已有同名客户，请修改名称');
        }
        try {
            $customer = Customer::create($data + ['tenant_id' => $tenantId]);
            if ((int)$customer->id > 0) {
                return (int)$customer->id;
            }
        } catch (\Throwable $error) {
            Log::error('客户创建失败: ' . $error->getMessage());
        }
        self::rejectField($field, '客户保存失败，请稍后重试');
    }

    public static function edit(array $params): array|false
    {
        $params = self::normalizeCustomerTypeParams($params);
        if ($params === false) {
            return false;
        }
        try {
            return Db::transaction(static fn() => self::editRecord($params));
        } catch (\DomainException | BusinessException $e) {
            self::setError($e->getMessage());
        } catch (\Throwable $e) {
            Log::error('客户编辑失败: ' . $e->getMessage());
            self::setError('操作失败，请稍后重试');
        }
        return false;
    }

    private static function editRecord(array $params): array|false
    {
        $tenantId = self::tenantId();
        CustomerNameGuard::lockTenant($tenantId);
        $model = Customer::where('id', (int)$params['id'])
            ->where('tenant_id', $tenantId)
            ->lock(true)
            ->findOrEmpty();
        if ($model->isEmpty()) {
            self::setError('客户不存在');
            return false;
        }

        $current = $model->toArray();
        $saveData = self::buildSaveData($params, $current);
        if ($saveData['customer_name'] === '') {
            self::setError('请输入客户名称');
            return false;
        }
        if (CustomerNameGuard::exists($tenantId, $saveData['customer_name'], (int)$model->id)) {
            self::setError('客户已存在');
            return false;
        }

        $oldParentId = (int)$model->parent_id;
        $newParentId = (int)$saveData['parent_id'];

        if ($newParentId > 0) {
            if ($newParentId === (int)$model->id) {
                self::setError('不能将客户绑定到自己名下');
                return false;
            }
            if (self::childrenCount((int)$model->id) > 0) {
                self::setError('当前客户已拥有下属子客户，暂不支持再次绑定');
                return false;
            }
            $parent = Customer::where('id', $newParentId)
                ->where('tenant_id', self::tenantId())
                ->findOrEmpty();
            if ($parent->isEmpty() || (int)$parent->parent_id > 0) {
                self::setError('所属客户不存在');
                return false;
            }
            $saveData['is_store'] = 1;
        } else {
            $saveData['is_store'] = 0;
        }

        $model->save($saveData);
        if ($oldParentId !== $newParentId) {
            self::refreshChildrenCount($oldParentId);
            self::refreshChildrenCount($newParentId);
        }
        return self::detail(['id' => (int)$model->id]);
    }

    public static function delete(array $params): array|false
    {
        $tenantId = self::tenantId();
        if ($tenantId <= 0) {
            self::setError('租户无效');
            return false;
        }
        $model = Customer::where('id', (int)$params['id'])
            ->where('tenant_id', $tenantId)
            ->findOrEmpty();
        if ($model->isEmpty()) {
            self::setError('客户不存在');
            return false;
        }

        $customerId = (int)$model->id;
        $parentId = (int)$model->parent_id;
        $affectedStoreCount = (int)Customer::where('parent_id', $customerId)
            ->where('tenant_id', $tenantId)
            ->count();

        // 业务占用检查
        $salesCount = SalesOrder::where('customer_id', $customerId)->where('tenant_id', $tenantId)->count();
        if ($salesCount > 0) {
            self::setError('该客户有关联销售单，请先删除相关订单后再删除');
            return false;
        }
        $returnCount = SalesReturnOrder::where('customer_id', $customerId)->where('tenant_id', $tenantId)->count();
        if ($returnCount > 0) {
            self::setError('该客户有关联退货单，请先删除相关订单后再删除');
            return false;
        }

        Db::startTrans();
        try {
            if ($affectedStoreCount > 0) {
                Customer::where('parent_id', $customerId)
                    ->where('tenant_id', $tenantId)
                    ->update([
                        'parent_id' => 0,
                        'is_store' => 0,
                    ]);
            }
            $model->delete();
            self::refreshChildrenCount($parentId);
            Db::commit();
            return [
                'id' => $customerId,
                'affected_store_count' => $affectedStoreCount,
            ];
        } catch (BusinessException $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        } catch (\Throwable $e) {
            Db::rollback();
            Log::error('客户删除失败: ' . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            self::setError('操作失败，请稍后重试');
            return false;
        }
    }

    public static function detail(array $params): array
    {
        $tenantId = self::tenantId();
        if ($tenantId <= 0) {
            return [];
        }
        $model = Customer::where('id', (int)$params['id'])
            ->where('tenant_id', $tenantId)
            ->findOrEmpty();
        if ($model->isEmpty()) {
            return [];
        }

        $detail = self::formatItem($model->toArray(), true, [], $tenantId);
        return [
            ...$detail,
            'delivery_vehicles' => CustomerDeliveryVehicleLogic::lists([
                'customer_id' => (int)$model->id,
            ]),
        ];
    }

    public static function children(array $params): array
    {
        $tenantId = self::tenantId();
        if ($tenantId <= 0) {
            return ['parent_id' => (int)$params['parent_id'], 'data' => []];
        }
        $parentId = (int)$params['parent_id'];
        $children = Customer::where('parent_id', $parentId)
            ->where('tenant_id', $tenantId)
            ->order(['customer_name' => 'asc', 'id' => 'desc'])
            ->select()
            ->toArray();

        return [
            'parent_id' => $parentId,
            'data' => self::formatList($children, false, $tenantId),
        ];
    }

    public static function summary(array $params): array
    {
        $tenantId = self::tenantId();
        if ($tenantId <= 0) {
            return [];
        }
        $parentId = (int)$params['parent_id'];
        $target = Customer::where('id', $parentId)->where('tenant_id', $tenantId)->findOrEmpty();
        $children = self::formatList(Customer::where('parent_id', $parentId)
            ->where('tenant_id', $tenantId)
            ->select()
            ->toArray(), false, $tenantId);
        $selfAmount = $target->isEmpty() ? '0.00' : (string)$target->order_receivable;
        $storeAmount = array_reduce($children, function ($sum, $item) {
            return bcadd($sum, (string)($item['order_receivable'] ?? '0.00'), 2);
        }, '0.00');

        return [
            'parent_id' => $parentId,
            'total_amount' => bcadd($selfAmount, $storeAmount, 2),
            'self_amount' => self::money($selfAmount),
            'store_amount' => self::money($storeAmount),
            'detail' => array_map(function ($item) {
                return [
                    'id' => (int)$item['id'],
                    'customer_name' => (string)$item['customer_name'],
                    'amount' => self::money($item['order_receivable'] ?? 0),
                    'last_transaction_date' => $item['last_transaction_date'] ?? '',
                    'ratio' => 0,
                ];
            }, $children),
        ];
    }

    public static function bindStore(array $params): array|false
    {
        $parentId = (int)$params['parent_id'];
        $storeId = (int)$params['store_id'];
        $parent = Customer::where('id', $parentId)->where('tenant_id', self::tenantId())->findOrEmpty();
        $store = Customer::where('id', $storeId)->where('tenant_id', self::tenantId())->findOrEmpty();

        if ($parent->isEmpty() || $store->isEmpty()) {
            self::setError('绑定失败，客户不存在');
            return false;
        }
        if ($parentId === $storeId) {
            self::setError('不能将客户绑定到自己名下');
            return false;
        }
        if ((int)$parent->parent_id > 0) {
            self::setError('子客户不可作为所属客户');
            return false;
        }
        if ((int)$store->parent_id > 0) {
            self::setError('该客户已绑定为子客户');
            return false;
        }
        if (self::childrenCount($storeId) > 0) {
            self::setError('当前客户已拥有下属子客户，暂不支持再次绑定');
            return false;
        }
        if ((int)$parent->is_disabled === 1) {
            self::setError('停用客户不可绑定子客户，请先启用');
            return false;
        }
        if ((int)$store->is_disabled === 1) {
            self::setError('停用客户不可绑定为子客户，请先启用');
            return false;
        }

        Db::startTrans();
        try {
            $store->save([
                'parent_id' => $parentId,
                'is_store' => 1,
            ]);
            self::refreshChildrenCount($parentId);
            Db::commit();
            return self::detail(['id' => $storeId]);
        } catch (BusinessException $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        } catch (\Throwable $e) {
            Db::rollback();
            Log::error('客户绑定子客户失败: ' . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            self::setError('操作失败，请稍后重试');
            return false;
        }
    }

    public static function unbindStore(array $params): array|false
    {
        $storeId = (int)($params['store_id'] ?? $params['id'] ?? 0);
        if ($storeId <= 0) {
            self::setError('子客户不存在');
            return false;
        }

        $store = Customer::where('id', $storeId)->where('tenant_id', self::tenantId())->findOrEmpty();
        if ($store->isEmpty()) {
            self::setError('子客户不存在');
            return false;
        }

        $oldParentId = (int)$store->parent_id;
        Db::startTrans();
        try {
            $store->save([
                'parent_id' => 0,
                'is_store' => 0,
            ]);
            self::refreshChildrenCount($oldParentId);
            Db::commit();
            return self::detail(['id' => $storeId]);
        } catch (BusinessException $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        } catch (\Throwable $e) {
            Db::rollback();
            Log::error('客户解除子客户失败: ' . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            self::setError('操作失败，请稍后重试');
            return false;
        }
    }

    public static function setStatus(array $params): array|false
    {
        $model = Customer::where('id', (int)$params['id'])
            ->where('tenant_id', self::tenantId())
            ->findOrEmpty();
        if ($model->isEmpty()) {
            self::setError('客户不存在');
            return false;
        }

        $isDisabled = self::normalizeDisabled($params['status'] ?? $params['is_disabled'] ?? 0);
        $cascadeChildren = self::truthy($params['cascade_children'] ?? null)
            || self::truthy($params['cascade_disable_children'] ?? null)
            || self::truthy($params['cascade_enable_children'] ?? null);

        Db::startTrans();
        try {
            $model->save(['is_disabled' => $isDisabled]);
            if ($cascadeChildren && (int)$model->parent_id === 0) {
                Customer::where('parent_id', (int)$model->id)
                    ->where('tenant_id', self::tenantId())
                    ->update(['is_disabled' => $isDisabled]);
            }
            Db::commit();
            return self::detail(['id' => (int)$model->id]);
        } catch (BusinessException $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        } catch (\Throwable $e) {
            Db::rollback();
            Log::error('客户状态设置失败: ' . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            self::setError('操作失败，请稍后重试');
            return false;
        }
    }

    public static function paymoney(array $params): array|false
    {
        $customerId = (int)$params['customer_id'];
        $tenantId = (int)(request()->tenantId ?? 0);
        if ($tenantId <= 0) {
            self::setError('租户无效');
            return false;
        }
        $customer = Customer::where('id', $customerId)
            ->where('tenant_id', $tenantId)
            ->findOrEmpty();
        if ($customer->isEmpty()) {
            self::setError('客户不存在');
            return false;
        }

        $amount = self::money(max(0, (float)($params['money'] ?? $params['amount'] ?? 0)));
        if (bccomp($amount, '0', 2) <= 0) {
            self::setError('请输入付款金额');
            return false;
        }

        Db::startTrans();
        try {
            if (FinanceIntegration::lock()) {
                self::setError('财务已启用，请通过财务收付款选择账户、日期与核销组成');
                Db::rollback();
                return false;
            }
            $model = Customer::where('id', $customerId)
                ->where('tenant_id', $tenantId)
                ->lock(true)
                ->findOrEmpty();
            if ($model->isEmpty()) {
                self::setError('客户不存在');
                Db::rollback();
                return false;
            }
            if ((int)$model->is_disabled === 1) {
                self::setError('停用客户不可付款，请先启用');
                Db::rollback();
                return false;
            }

            $beforeReceivable = (string)($model->order_receivable ?? '0.00');
            if (bccomp($amount, $beforeReceivable, 2) > 0) {
                self::setError('收款金额不能超过当前欠额');
                Db::rollback();
                return false;
            }
            $orderSn = 'RECEIVE-' . date('YmdHis') . '-' . $customerId . '-' . random_int(1000, 9999);
            if (!FinanceService::reduceReceivable(
                $customerId,
                $amount,
                0,
                'manual_receipt',
                $orderSn,
                ReceivableFlow::TYPE_PAYMENT,
                trim((string)($params['remark'] ?? '客户收款'))
            )) {
                self::setError('收款失败，请稍后重试');
                Db::rollback();
                return false;
            }
            Db::commit();
            return self::detail(['id' => $customerId]);
        } catch (BusinessException $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        } catch (\Throwable $e) {
            Db::rollback();
            Log::error('客户付款失败: ' . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            self::setError('操作失败，请稍后重试');
            return false;
        }
    }

    public static function salesHistory(array $params): array
    {
        $customerId = (int)($params['customer_id'] ?? 0);
        if ($customerId <= 0) {
            return ['data' => [], 'total' => 0, 'page' => 1, 'pagesize' => 15];
        }

        $page = max(1, (int)($params['page'] ?? 1));
        $pageSize = max(1, min(100, (int)($params['pagesize'] ?? 15)));

        // 查询客户信息，判断是否为主客户（parent_id=0）
        $tenantId = self::tenantId();
        if ($tenantId <= 0) {
            return ['data' => [], 'total' => 0, 'page' => $page, 'pagesize' => $pageSize];
        }
        $customer = Customer::where('id', $customerId)->where('tenant_id', $tenantId)->findOrEmpty();
        if ($customer->isEmpty()) {
            return ['data' => [], 'total' => 0, 'page' => $page, 'pagesize' => $pageSize];
        }

        // 构建 customer_id 查询条件：主客户包含所有子客户的销售单
        $customerIds = [$customerId];
        if ((int)$customer->parent_id === 0) {
            $childIds = Customer::where('parent_id', $customerId)->where('tenant_id', $tenantId)->column('id');
            if (!empty($childIds)) {
                $customerIds = array_merge($customerIds, array_map('intval', $childIds));
            }
        }

        $query = SalesOrder::whereIn('customer_id', $customerIds)
            ->where('tenant_id', $tenantId)
            ->order(['datetimesingle' => 'desc', 'id' => 'desc']);

        // 可选时间范围
        $startTime = (int)($params['start_time'] ?? 0);
        $endTime = (int)($params['end_time'] ?? 0);
        if ($startTime > 0) {
            $query->where('datetimesingle', '>=', $startTime);
        }
        if ($endTime > 0) {
            $query->where('datetimesingle', '<=', $endTime);
        }

        $total = $query->count();
        $items = $query->page($page, $pageSize)->select()->toArray();

        // 批量查询订单商品明细
        $orderIds = array_map(fn($item) => (int)$item['id'], $items);
        $goodsMap = [];
        if (!empty($orderIds)) {
            $goodsRows = OrderGoods::where('order_type', 'sales')
                ->whereIn('order_id', $orderIds)
                ->order(['sort' => 'asc', 'id' => 'asc'])
                ->select()
                ->toArray();
            foreach ($goodsRows as $row) {
                $orderId = (int)$row['order_id'];
                $goodsMap[$orderId][] = [
                    'goods_id' => (int)($row['goods_id'] ?? 0),
                    'name' => (string)($row['name'] ?? ''),
                    'units' => (string)($row['units'] ?? ''),
                    'number' => rtrim(rtrim(number_format(max(0, (float)($row['number'] ?? 0)), 4, '.', ''), '0'), '.'),
                    'price' => self::money($row['price'] ?? 0),
                    'amount' => self::money($row['amount'] ?? 0),
                ];
            }
        }

        $reportIds = [];
        foreach ($items as $item) {
            if (($item['source_type'] ?? '') === 'customer_report' && (int)$item['source_id'] > 0) {
                $reportIds[] = (int)$item['source_id'];
            }
        }
        $issuedDocuments = $reportIds ? Db::name('customer_report_sales_document')
            ->where('tenant_id', $tenantId)->whereIn('report_id', array_unique($reportIds))->column('id', 'report_id') : [];
        $data = array_map(function ($item) use ($goodsMap, $issuedDocuments) {
            $datetimeInt = (int)($item['datetimesingle'] ?? 0);
            $reportId = ($item['source_type'] ?? '') === 'customer_report' ? (int)$item['source_id'] : 0;
            return [
                'id' => (int)$item['id'],
                'order_sn' => (string)$item['order_sn'],
                'order_money' => number_format(max(0, (float)($item['order_money'] ?? 0)), 2, '.', ''),
                'order_pay_money' => number_format(max(0, (float)($item['order_pay_money'] ?? 0)), 2, '.', ''),
                'order_arrears_money' => number_format(max(0, (float)($item['order_arrears_money'] ?? 0)), 2, '.', ''),
                'customer_name' => (string)($item['customer_name'] ?? ''),
                'datetimesingle' => $datetimeInt,
                'created_at' => $datetimeInt > 0 ? date('Y-m-d', $datetimeInt) : '',
                'createdate' => $datetimeInt > 0 ? date('Y-m-d', $datetimeInt) : '',
                'status' => (int)($item['status'] ?? 1),
                'source_type' => (string)($item['source_type'] ?? ''),
                'source_report_id' => $reportId,
                'issued_sales_document_id' => (int)($issuedDocuments[$reportId] ?? 0),
                'document_kind' => SalesOrderLogic::salesDocumentKind($item),
                'remarks' => (string)($item['remarks'] ?? ''),
                'goods' => $goodsMap[(int)$item['id']] ?? [],
            ];
        }, $items);

        return [
            'data' => $data,
            'total' => $total,
            'page' => $page,
            'pagesize' => $pageSize,
        ];
    }

    public static function receivableSummary(array $params): array
    {
        $page = max(1, (int)($params['page'] ?? 1));
        $pageSize = max(1, (int)($params['pagesize'] ?? 20));
        $tenantId = self::tenantId();
        if ($tenantId <= 0) {
            return [
                'customers' => [],
                'total_amount' => '0.00',
                'customer_count' => 0,
                'store_count' => 0,
                'current_page' => $page,
                'page' => $page,
                'last_page' => 1,
                'total' => 0,
                'pagesize' => $pageSize,
                'has_more' => false,
            ];
        }
        $query = Customer::where('parent_id', 0)
            ->where('tenant_id', $tenantId);
        $status = $params['status'] ?? 'all';
        if ($status !== '' && $status !== 'all') {
            $query->where('is_disabled', self::normalizeDisabled($status));
        }
        $keyword = trim((string)($params['keyword'] ?? $params['name'] ?? ''));
        if ($keyword !== '') {
            $query->whereLike('customer_name', '%' . $keyword . '%');
        }
        $total = $query->count();
        $rows = $query->order(['customer_name' => 'asc', 'id' => 'desc'])
            ->limit(($page - 1) * $pageSize, $pageSize)
            ->select()
            ->toArray();
        $customers = self::formatList($rows, true, $tenantId);
        $totalAmount = array_reduce($customers, function ($sum, $item) {
            return bcadd($sum, (string)($item['total_receivable'] ?? $item['order_receivable'] ?? '0.00'), 2);
        }, '0.00');
        $storeCount = array_reduce($customers, function ($sum, $item) {
            return $sum + (int)($item['children_count'] ?? 0);
        }, 0);

        return [
            'customers' => $customers,
            'total_amount' => self::money($totalAmount),
            'customer_count' => $total,
            'store_count' => $storeCount,
            'current_page' => $page,
            'page' => $page,
            'last_page' => max(1, (int)ceil($total / $pageSize)),
            'total' => $total,
            'pagesize' => $pageSize,
            'has_more' => $page < max(1, (int)ceil($total / $pageSize)),
        ];
    }

    public static function formatList(array $rows, bool $includeChildren = false, ?int $tenantId = null): array
    {
        $tenantId = $tenantId ?? self::tenantId();
        if ($tenantId <= 0) {
            return [];
        }
        $parentIds = array_values(array_unique(array_filter(array_map(fn($item) => (int)($item['parent_id'] ?? 0), $rows))));
        $parentMap = self::parentNameMap($parentIds, $tenantId);

        return array_map(fn($item) => self::formatItem($item, $includeChildren, $parentMap, $tenantId), $rows);
    }

    public static function formatItem(array $item, bool $includeChildren = false, array $parentMap = [], ?int $tenantId = null): array
    {
        $tenantId = $tenantId ?? self::tenantId();
        if ($tenantId <= 0) {
            return [];
        }
        $id = (int)($item['id'] ?? 0);
        $parentId = (int)($item['parent_id'] ?? 0);
        $childrenRows = $includeChildren && $id > 0
            ? Customer::where('parent_id', $id)
                ->where('tenant_id', $tenantId)
                ->order(['customer_name' => 'asc', 'id' => 'desc'])
                ->select()
                ->toArray()
            : [];
        $children = $includeChildren ? self::formatList($childrenRows, false, $tenantId) : null;
        $childrenCount = count($childrenRows) ?: (int)($item['children_count'] ?? 0);
        $selfReceivable = (string)($item['order_receivable'] ?? '0.00');
        $childrenReceivable = array_reduce($children ?: [], function ($sum, $child) {
            return bcadd($sum, (string)($child['order_receivable'] ?? '0.00'), 2);
        }, '0.00');
        $isDisabled = (int)($item['is_disabled'] ?? 0);
        $isStore = $parentId > 0 || (int)($item['is_store'] ?? 0) === 1;
        $customerType = $isStore ? 'store' : 'customer';

        return [
            'id' => $id,
            'tenant_id' => $tenantId,
            'customer_name' => (string)($item['customer_name'] ?? ''),
            'contact' => (string)($item['contact'] ?? ''),
            'phone' => (string)($item['phone'] ?? ''),
            'customer_mobile' => (string)($item['phone'] ?? ''),
            'address' => (string)($item['address'] ?? ''),
            'remark' => (string)($item['remark'] ?? ''),
            'customer_remark' => (string)($item['remark'] ?? ''),
            'parent_id' => $parentId > 0 ? $parentId : null,
            'parent_name' => $parentMap[$parentId] ?? '',
            'is_store' => $isStore ? 1 : 0,
            'children_count' => $childrenCount,
            'children' => $includeChildren ? $children : null,
            'stores' => $includeChildren ? $children : null,
            'is_disabled' => $isDisabled,
            'status' => $isDisabled === 1 ? 'disabled' : 'enabled',
            'status_text' => $isDisabled === 1 ? '停用' : '启用',
            'is_enabled' => $isDisabled === 1 ? 0 : 1,
            'customer_type' => $customerType,
            'customer_type_label' => self::customerTypeLabel($customerType),
            'order_receivable' => self::money($selfReceivable),
            'order_money' => self::money($item['order_money'] ?? 0),
            'order_pay_money' => self::money($item['order_pay_money'] ?? 0),
            'total_receivable' => bcadd($selfReceivable, $childrenReceivable, 2),
            'last_transaction_date' => self::dateText($item['update_time'] ?? $item['create_time'] ?? ''),
            'create_time' => $item['create_time'] ?? '',
            'update_time' => $item['update_time'] ?? '',
        ];
    }

    public static function normalizeDisabled(mixed $status): int
    {
        if ($status === 1 || $status === '1' || $status === 'disabled' || $status === 'inactive' || $status === false || $status === 'false') {
            return 1;
        }
        return 0;
    }

    protected static function normalizeCustomerTypeParams(array $params): array|false
    {
        $customerType = self::normalizeCustomerType((string)($params['customer_type'] ?? ''));
        if ($customerType === '') {
            return $params;
        }

        $parentId = (int)($params['parent_id'] ?? 0);
        if ($customerType === 'store' && $parentId <= 0) {
            self::setError('请选择所属独立客户');
            return false;
        }
        if ($customerType === 'customer' && (!array_key_exists('parent_id', $params) || $params['parent_id'] === '')) {
            $params['parent_id'] = 0;
        }

        return $params;
    }

    protected static function normalizeCustomerType(string $type): string
    {
        $type = strtolower(trim($type));
        if (in_array($type, ['customer', 'parent', 'master', 'independent', 'independent_customer'], true)) {
            return 'customer';
        }
        if (in_array($type, ['store', 'sub_customer', 'child', 'children'], true)) {
            return 'store';
        }
        return '';
    }

    protected static function customerTypeLabel(string $type): string
    {
        return $type === 'store' ? '子客户' : '独立客户';
    }

    protected static function buildSaveData(array $params, array $current = []): array
    {
        $status = $params['status'] ?? ($params['is_disabled'] ?? ($current['is_disabled'] ?? 0));

        return [
            'customer_name' => trim((string)($params['customer_name'] ?? ($current['customer_name'] ?? ''))),
            'contact' => trim((string)($params['contact'] ?? ($current['contact'] ?? ''))),
            'phone' => trim((string)($params['phone'] ?? $params['customer_mobile'] ?? ($current['phone'] ?? ''))),
            'address' => trim((string)($params['address'] ?? ($current['address'] ?? ''))),
            'remark' => trim((string)($params['remark'] ?? ($current['remark'] ?? ''))),
            'parent_id' => (int)($params['parent_id'] ?? ($current['parent_id'] ?? 0)),
            'is_store' => (int)($current['is_store'] ?? 0),
            'is_disabled' => self::normalizeDisabled($status),
            'order_receivable' => self::money($current['order_receivable'] ?? 0),
            'order_money' => self::money($current['order_money'] ?? 0),
            'order_pay_money' => self::money($current['order_pay_money'] ?? 0),
        ];
    }

    protected static function childrenCount(int $customerId): int
    {
        if ($customerId <= 0) {
            return 0;
        }
        return (int)Customer::where('parent_id', $customerId)
            ->where('tenant_id', self::tenantId())
            ->count();
    }

    protected static function refreshChildrenCount(int $customerId): void
    {
        if ($customerId <= 0) {
            return;
        }
        Customer::where('id', $customerId)
            ->where('tenant_id', self::tenantId())
            ->update(['children_count' => self::childrenCount($customerId)]);
    }

    protected static function parentNameMap(array $parentIds, int $tenantId): array
    {
        if ($tenantId <= 0 || empty($parentIds)) {
            return [];
        }
        return Customer::whereIn('id', $parentIds)
            ->where('tenant_id', $tenantId)
            ->column('customer_name', 'id');
    }

    protected static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    private static function tenantId(): int
    {
        $tenantId = (int)(request()->tenantId ?? 0);
        return $tenantId > 0 ? $tenantId : 0;
    }

    protected static function money(mixed $value): string
    {
        return number_format(max(0, (float)$value), 2, '.', '');
    }

    protected static function dateText(mixed $value): string
    {
        if (is_numeric($value)) {
            return date('Y-m-d', (int)$value);
        }
        $text = (string)$value;
        return strlen($text) >= 10 ? substr($text, 0, 10) : $text;
    }
}
