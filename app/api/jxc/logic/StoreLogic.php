<?php

namespace app\api\jxc\logic;

use app\common\logic\BaseLogic;
use app\common\model\jxc\Customer;
use app\common\service\jxc\CustomerNameGuard;
use app\common\service\jxc\StoreMembershipService;
use app\common\service\jxc\TenantClosureService;
use think\facade\Db;

class StoreLogic extends BaseLogic
{
    private const SETTINGS_DEFAULTS = ['show_one' => 2, 'fontsize' => 2, 'show_qian' => 1, 'show_sale' => 1];
    private const SETTINGS_TYPE = 'jxc_store_preferences';
    /**
     * 获取店铺信息
     * 基于当前租户的主客户信息（或指定的 store_id）
     */
    public static function getStoreInfo(array $params): array
    {
        $userId = (int)(request()->adminInfo['user_id'] ?? request()->userId ?? 0);
        $tenantId = (int)(request()->tenantId ?? 0);
        $fromUserToken = (bool)(request()->jxcFromUserToken ?? false);

        if (!$fromUserToken && $tenantId > 0) {
            $tenant = Db::name('tenant')
                ->where('id', $tenantId)
                ->whereNull('delete_time')
                ->find();
            return $tenant ? self::withSalesPrecision(self::formatTenantStore((array)$tenant)) : [];
        }

        if ($userId > 0) {
            return self::withSalesPrecision(StoreMembershipService::currentTenant($userId, $tenantId));
        }

        // 如果传了 store_id，查指定店铺
        $storeId = (int)($params['store_id'] ?? $params['id'] ?? 0);
        if ($storeId > 0) {
            $store = Customer::where('id', $storeId)->where('is_store', 1)->findOrEmpty();
        } else {
            // 默认获取当前租户下第一个店铺
            $store = Customer::where('is_store', 1)->findOrEmpty();
        }

        if ($store->isEmpty()) {
            return [];
        }

        return self::formatStore($store->toArray());
    }

    /**
     * 更新店铺设置
     */
    public static function setStore(array $params): array|false
    {
        $userId = (int)(request()->adminInfo['user_id'] ?? request()->userId ?? 0);
        $tenantId = (int)(request()->tenantId ?? 0);
        $fromUserToken = (bool)(request()->jxcFromUserToken ?? false);

        if (array_intersect_key($params, self::SETTINGS_DEFAULTS)) {
            return self::savePreferences($tenantId, $params);
        }

        if (!$fromUserToken && $tenantId > 0) {
            $name = trim((string)($params['store_name'] ?? $params['tenant_name'] ?? $params['name'] ?? ''));
            $updateData = [];
            if ($name !== '') $updateData['name'] = $name;
            if (isset($params['avatar'])) $updateData['avatar'] = (string)$params['avatar'];
            if (isset($params['tel'])) $updateData['tel'] = (string)$params['tel'];
            if (isset($params['phone'])) $updateData['tel'] = (string)$params['phone'];
            if (isset($params['notes'])) $updateData['notes'] = (string)$params['notes'];
            if (isset($params['remark'])) $updateData['notes'] = (string)$params['remark'];

            if (empty($updateData)) {
                self::setError('无更新内容');
                return false;
            }

            $updateData['update_time'] = time();
            Db::name('tenant')->where('id', $tenantId)->update($updateData);
            $tenant = Db::name('tenant')->where('id', $tenantId)->whereNull('delete_time')->find();
            return $tenant ? self::formatTenantStore((array)$tenant) : [];
        }

        if ($fromUserToken) {
            if (!StoreMembershipService::requireCurrentMembership($userId, $tenantId)) {
                StoreMembershipService::rejectMembership($userId);
                self::setError('无权访问该店铺');
                return false;
            }

            $name = trim((string)($params['store_name'] ?? $params['tenant_name'] ?? $params['name'] ?? ''));
            $updateData = [];
            if ($name !== '') $updateData['name'] = $name;
            if (isset($params['avatar'])) $updateData['avatar'] = (string)$params['avatar'];
            if (isset($params['tel'])) $updateData['tel'] = (string)$params['tel'];
            if (isset($params['phone'])) $updateData['tel'] = (string)$params['phone'];
            if (isset($params['notes'])) $updateData['notes'] = (string)$params['notes'];
            if (isset($params['remark'])) $updateData['notes'] = (string)$params['remark'];

            if (empty($updateData)) {
                self::setError('无更新内容');
                return false;
            }
            $updateData['update_time'] = time();
            Db::name('tenant')->where('id', $tenantId)->update($updateData);
            return StoreMembershipService::currentTenant($userId, $tenantId);
        }

        $updateData = [];
        if (isset($params['store_name'])) $updateData['customer_name'] = trim((string)$params['store_name']);
        if (isset($params['customer_name'])) $updateData['customer_name'] = trim((string)$params['customer_name']);
        if (isset($params['name'])) $updateData['customer_name'] = trim((string)$params['name']);
        if (isset($params['contact'])) $updateData['contact'] = trim((string)$params['contact']);
        if (isset($params['phone'])) $updateData['phone'] = trim((string)$params['phone']);
        if (isset($params['address'])) $updateData['address'] = trim((string)$params['address']);
        if (isset($params['remark'])) $updateData['remark'] = trim((string)$params['remark']);

        $settings = self::extractSettings($params);
        if (empty($updateData) && !empty($settings)) {
            return ['settings' => $settings];
        }
        if (empty($updateData)) {
            self::setError('无更新内容');
            return false;
        }

        // 只有缺少门店上下文时才会走到这里，不能回退到任意一个子客户改名。
        self::setError('请先选择门店');
        return false;
    }

    /**
     * 创建新店铺（在指定主客户下创建门店）
     */
    public static function createStore(array $params): array|false
    {
        $userId = (int)(request()->adminInfo['user_id'] ?? request()->userId ?? 0);
        if ($userId > 0) {
            try {
                return StoreMembershipService::createStore($userId, $params, request()->header('token'));
            } catch (\Throwable $e) {
                self::setError($e->getMessage());
                return false;
            }
        }

        $parentId = (int)($params['parent_id'] ?? $params['customer_id'] ?? 0);
        $name = trim((string)($params['store_name'] ?? $params['customer_name'] ?? $params['name'] ?? ''));

        if (empty($name)) {
            self::setError('店铺名称不能为空');
            return false;
        }

        try {
            return Db::transaction(static fn() => self::createCustomerStore($params, $parentId, $name));
        } catch (\DomainException $error) {
            self::setError($error->getMessage());
            return false;
        }
    }

    private static function createCustomerStore(array $params, int $parentId, string $name): array
    {
        $tenantId = self::currentTenantId();
        CustomerNameGuard::lockTenant($tenantId);
        if (CustomerNameGuard::exists($tenantId, $name)) {
            throw new \DomainException('客户已存在');
        }
        if ($parentId > 0) {
            $parent = Customer::where('tenant_id', $tenantId)->where('id', $parentId)->lock(true)->findOrEmpty();
            if ($parent->isEmpty() || (int)$parent->parent_id > 0 || (int)$parent->is_disabled === 1) {
                throw new \DomainException('请选择有效的主客户');
            }
        }

        $store = Customer::create([
            'tenant_id' => $tenantId,
            'customer_name' => $name,
            'contact' => trim((string)($params['contact'] ?? (isset($params['store_name']) ? ($params['name'] ?? '') : ''))),
            'phone' => trim((string)($params['phone'] ?? '')),
            'address' => trim((string)($params['address'] ?? '')),
            'remark' => trim((string)($params['remark'] ?? '')),
            'parent_id' => $parentId,
            'is_store' => 1,
        ]);

        // 更新主客户的 children_count
        if ($parentId > 0) {
            $childrenCount = Customer::where('tenant_id', $tenantId)->where('parent_id', $parentId)->where('is_store', 1)->count();
            Customer::where('tenant_id', $tenantId)->where('id', $parentId)->update(['children_count' => $childrenCount]);
        }

        return self::formatStore($store->toArray());
    }

    public static function listStores(): array
    {
        $userId = (int)(request()->adminInfo['user_id'] ?? request()->userId ?? 0);
        $tenantId = (int)(request()->tenantId ?? 0);
        $fromUserToken = (bool)(request()->jxcFromUserToken ?? false);

        if (!$fromUserToken && $tenantId > 0) {
            $tenant = Db::name('tenant')
                ->where('id', $tenantId)
                ->whereNull('delete_time')
                ->find();
            return $tenant ? [self::formatTenantStore((array)$tenant)] : [];
        }

        return StoreMembershipService::listTenants($userId);
    }

    public static function status(): array
    {
        $userId = (int)(request()->adminInfo['user_id'] ?? request()->userId ?? 0);
        $tenantId = (int)(request()->tenantId ?? 0);
        $fromUserToken = (bool)(request()->jxcFromUserToken ?? false);

        if (!$fromUserToken && $tenantId > 0) {
            $tenant = Db::name('tenant')
                ->where('id', $tenantId)
                ->whereNull('delete_time')
                ->find();
            $currentStore = $tenant ? self::formatTenantStore((array)$tenant) : null;

            return self::formatStoreStatus([
                'has_store' => !empty($currentStore),
                'needs_store_setup' => empty($currentStore),
                'needs_store_switch' => false,
                'store_count' => !empty($currentStore) ? 1 : 0,
                'current_store_id' => $currentStore['id'] ?? 0,
                'current_store' => $currentStore,
                'actions' => [
                    'create' => false,
                    'join' => false,
                    'switch' => false,
                ],
            ]);
        }

        $stores = StoreMembershipService::listTenants($userId);
        $currentStore = null;
        if ($tenantId > 0) {
            $currentStore = StoreMembershipService::currentTenant($userId, $tenantId);
            if (empty($currentStore)) {
                $currentStore = null;
            }
        }

        $storeCount = count($stores);
        $hasStore = $storeCount > 0 || !empty($currentStore);
        $needsStoreSetup = !$hasStore;
        $needsStoreSwitch = $hasStore && empty($currentStore);
        $canCreateStore = !StoreMembershipService::hasCreatedStore($userId);

        return self::formatStoreStatus([
            'has_store' => $hasStore,
            'needs_store_setup' => $needsStoreSetup,
            'needs_store_switch' => $needsStoreSwitch,
            'store_count' => $storeCount,
            'current_store_id' => (int)($currentStore['id'] ?? $currentStore['tenant_id'] ?? 0),
            'current_store' => $currentStore,
            'actions' => [
                'create' => $canCreateStore,
                'join' => false,
                'switch' => $needsStoreSwitch || $storeCount > 1,
            ],
        ]);
    }

    public static function closurePreview(): array|false
    {
        try {
            return TenantClosureService::preview(self::currentUserId(), self::currentTenantId());
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function confirmTenantPermanentClosure(array $params): array|false
    {
        try {
            return TenantClosureService::close(
                self::currentUserId(),
                self::currentTenantId(),
                $params
            );
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function closureStatus(array $params): array|false
    {
        try {
            return TenantClosureService::status(
                self::currentUserId(),
                (string)($params['receipt_id'] ?? $params['public_id'] ?? '')
            );
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function retryClosure(array $params): array|false
    {
        try {
            return TenantClosureService::retry(
                self::currentUserId(),
                (string)($params['receipt_id'] ?? $params['public_id'] ?? '')
            );
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function switchStore(array $params): array|false
    {
        try {
            $userId = (int)(request()->adminInfo['user_id'] ?? request()->userId ?? 0);
            $tenantId = (int)($params['tenant_id'] ?? $params['store_id'] ?? $params['id'] ?? 0);
            return StoreMembershipService::switchTenant($userId, $tenantId, request()->header('token'));
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    protected static function formatStore(array $item): array
    {
        return [
            'id' => (int)($item['id'] ?? 0),
            'name' => (string)($item['customer_name'] ?? ''),
            'customer_name' => (string)($item['customer_name'] ?? ''),
            'contact' => (string)($item['contact'] ?? ''),
            'phone' => (string)($item['phone'] ?? ''),
            'address' => (string)($item['address'] ?? ''),
            'remark' => (string)($item['remark'] ?? ''),
            'parent_id' => (int)($item['parent_id'] ?? 0),
            'is_store' => (int)($item['is_store'] ?? 0),
            'create_time' => $item['create_time'] ?? '',
            'update_time' => $item['update_time'] ?? '',
        ];
    }

    protected static function formatTenantStore(array $item): array
    {
        $tenantId = (int)($item['id'] ?? $item['tenant_id'] ?? 0);

        return [
            'id' => $tenantId,
            'tenant_id' => $tenantId,
            'sn' => (string)($item['sn'] ?? ''),
            'name' => (string)($item['name'] ?? ''),
            'store_name' => (string)($item['name'] ?? ''),
            'avatar' => (string)($item['avatar'] ?? ''),
            'tel' => (string)($item['tel'] ?? ''),
            'phone' => (string)($item['tel'] ?? ''),
            'disable' => (int)($item['disable'] ?? 0),
            'notes' => (string)($item['notes'] ?? ''),
            'remark' => (string)($item['notes'] ?? ''),
            'create_time' => $item['create_time'] ?? '',
            'update_time' => $item['update_time'] ?? '',
        ];
    }

    protected static function formatStoreStatus(array $status): array
    {
        return [
            'has_store' => (bool)($status['has_store'] ?? false),
            'needs_store_setup' => (bool)($status['needs_store_setup'] ?? false),
            'needs_store_switch' => (bool)($status['needs_store_switch'] ?? false),
            'store_count' => (int)($status['store_count'] ?? 0),
            'current_store_id' => (int)($status['current_store_id'] ?? 0),
            'current_store' => empty($status['current_store']) ? null : self::withPreferences($status['current_store']),
            'actions' => [
                'create' => (bool)($status['actions']['create'] ?? false),
                'join' => (bool)($status['actions']['join'] ?? false),
                'switch' => (bool)($status['actions']['switch'] ?? false),
            ],
        ];
    }

    private static function withPreferences(array $store): array
    {
        if (!$store) {
            return [];
        }
        $tenant = (int)($store['tenant_id'] ?? $store['id']);
        $saved = Db::name('tenant_config')->where('tenant_id', $tenant)->where('type', self::SETTINGS_TYPE)
            ->whereIn('name', array_keys(self::SETTINGS_DEFAULTS))->column('value', 'name');
        $settings = self::SETTINGS_DEFAULTS;
        foreach ($saved as $field => $value) {
            $settings[$field] = (int)$value;
        }
        return array_replace($store, $settings);
    }

    private static function withSalesPrecision(array $store): array
    {
        if (!$store) {
            return [];
        }
        return self::withPreferences($store) + [
            'sales_precision' => FinanceSalesPrecision::rules(0),
            'can_set_sales_precision' => FinanceAccess::owner(),
        ];
    }

    private static function savePreferences(int $tenant, array $params): array|false
    {
        if (!FinanceAccess::owner() || $tenant <= 0) {
            self::setError('仅当前门店的店主可修改系统设置');
            return false;
        }
        if (isset($params['expected_tenant_id']) && (string)$params['expected_tenant_id'] !== (string)$tenant) {
            self::setError('当前门店已变化，请重新进入');
            return false;
        }
        $settings = array_intersect_key($params, self::SETTINGS_DEFAULTS);
        foreach ($settings as $value) {
            if (!in_array($value, [1, 2, '1', '2'], true)) {
                self::setError('系统设置选项无效，请重新选择');
                return false;
            }
        }
        return Db::transaction(static function () use ($tenant, $settings) {
            $store = Db::name('tenant')->where('id', $tenant)->whereNull('delete_time')->lock(true)->find();
            if (!$store) {
                self::setError('店铺不存在');
                return false;
            }
            foreach ($settings as $name => $value) {
                $query = Db::name('tenant_config')->where('tenant_id', $tenant)->where('type', self::SETTINGS_TYPE)->where('name', $name);
                $id = $query->value('id');
                if ($id) {
                    Db::name('tenant_config')->where('id', $id)->where('tenant_id', $tenant)->update(['value' => (string)$value]);
                } else {
                    Db::name('tenant_config')->insert(['tenant_id' => $tenant, 'type' => self::SETTINGS_TYPE, 'name' => $name, 'value' => (string)$value]);
                }
            }
            return self::withPreferences(self::formatTenantStore($store));
        });
    }

    protected static function extractSettings(array $params): array
    {
        $allowedKeys = [
            'fontsize',
            'show_one',
            'show_qian',
            'show_sale',
            'print_fontsize',
            'print_bill_style',
        ];

        $settings = [];
        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $params)) {
                $settings[$key] = $params[$key];
            }
        }

        return $settings;
    }

    private static function currentUserId(): int
    {
        return (int)(request()->adminInfo['user_id'] ?? request()->userId ?? 0);
    }

    private static function currentTenantId(): int
    {
        return (int)(request()->tenantId ?? 0);
    }
}
