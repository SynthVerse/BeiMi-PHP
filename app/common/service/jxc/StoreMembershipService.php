<?php

declare(strict_types=1);

namespace app\common\service\jxc;

use app\common\cache\UserTokenCache;
use app\common\model\tenant\Tenant;
use think\facade\Db;
use think\facade\Log;

class StoreMembershipService
{
    private const AUTO_PROVISION_NOTE = '微信小程序用户自动创建';

    public const ROLE_OWNER = 'owner';
    public const STATUS_ACTIVE = 1;

    public static function createStore(int $userId, array $params, ?string $token = null): array
    {
        $name = trim((string)($params['name'] ?? $params['store_name'] ?? $params['tenant_name'] ?? ''));
        if ($userId <= 0) {
            throw new \RuntimeException('请先登录');
        }
        if ($name === '') {
            throw new \RuntimeException('店铺名称不能为空');
        }

        return Db::transaction(function () use ($userId, $params, $name, $token) {
            $lockedUserId = (int)Db::name('user')->where('id', $userId)->lock(true)->value('id');
            if ($lockedUserId <= 0) {
                throw new \RuntimeException('请先登录');
            }
            if (self::hasCreatedStore($userId)) {
                throw new \RuntimeException('已有店铺，请勿重复创建');
            }

            $time = time();
            $sn = Tenant::createUserSn();
            $tenantId = (int)Db::name('tenant')->insertGetId([
                'sn'                  => $sn,
                'name'                => $name,
                'avatar'              => (string)($params['avatar'] ?? ''),
                'tel'                 => (string)($params['tel'] ?? $params['phone'] ?? ''),
                'domain_alias'        => '',
                'domain_alias_enable' => 0,
                'disable'             => 0,
                'notes'               => (string)($params['notes'] ?? $params['remark'] ?? ''),
                'tactics'             => 0,
                'expired_time'        => $time,
                'create_time'         => $time,
                'update_time'         => $time,
            ]);

            if ($tenantId <= 0) {
                throw new \RuntimeException('创建店铺失败');
            }

            Db::name('tenant_member')->insert([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'role' => self::ROLE_OWNER,
                'status' => self::STATUS_ACTIVE,
                'inviter_id' => 0,
                'joined_at' => $time,
                'create_time' => $time,
                'update_time' => $time,
            ]);
            DefaultDataInitService::initForTenant($tenantId);
            StoreFinanceStart::initialize($tenantId, $time, $userId);
            self::setCurrentTenant($userId, $tenantId, $token);

            Log::info('[StoreMembership] store created', [
                'user_id' => $userId,
                'tenant_id' => $tenantId,
            ]);

            return self::formatTenant((array)Db::name('tenant')->where('id', $tenantId)->find());
        });
    }

    public static function switchTenant(int $userId, int $tenantId, ?string $token = null): array
    {
        if ($userId <= 0) {
            throw new \RuntimeException('请先登录');
        }
        if (!self::isOperatingOwner($userId, $tenantId)) {
            throw new \RuntimeException('无权访问该店铺');
        }

        $tenant = Db::name('tenant')->where('id', $tenantId)->whereNull('delete_time')->find();
        if (!$tenant || (int)($tenant['disable'] ?? 0) === 1) {
            throw new \RuntimeException('店铺不可用');
        }

        self::setCurrentTenant($userId, $tenantId, $token);
        return self::formatTenant((array)$tenant);
    }

    public static function listTenants(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $rows = Db::name('tenant_member')
            ->alias('m')
            ->join('tenant t', 't.id = m.tenant_id')
            ->where('m.user_id', $userId)
            ->where('m.role', self::ROLE_OWNER)
            ->where('m.inviter_id', 0)
            ->where('m.status', self::STATUS_ACTIVE)
            ->whereNull('m.delete_time')
            ->whereNull('t.delete_time')
            ->where('t.disable', 0)
            ->field('t.id,t.sn,t.name,t.avatar,t.tel,t.disable,t.notes,t.create_time')
            ->order('m.id desc')
            ->select()
            ->toArray();

        return array_map(fn($row) => self::formatTenant((array)$row), $rows);
    }

    public static function hasCreatedStore(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        return Db::name('tenant_member')
            ->alias('m')
            ->join('tenant t', 't.id = m.tenant_id')
            ->where('m.user_id', $userId)
            ->where('m.role', self::ROLE_OWNER)
            ->where('m.inviter_id', 0)
            ->where('m.status', self::STATUS_ACTIVE)
            ->whereNull('m.delete_time')
            ->whereNull('t.delete_time')
            ->whereRaw('(`t`.`notes` IS NULL OR `t`.`notes` <> ?)', [self::AUTO_PROVISION_NOTE])
            ->count() > 0;
    }

    public static function currentTenant(int $userId, int $tenantId): array
    {
        if ($tenantId <= 0 || $userId <= 0) {
            return [];
        }
        $tenant = Db::name('tenant')->where('id', $tenantId)->whereNull('delete_time')->find();
        if (!$tenant || (int)($tenant['disable'] ?? 0) !== 0 || !self::isOperatingOwner($userId, $tenantId)) {
            return [];
        }
        return self::formatTenant((array)$tenant);
    }

    public static function requireCurrentMembership(int $userId, int $tenantId): bool
    {
        return self::isOperatingOwner($userId, $tenantId);
    }

    public static function isOperatingOwner(int $userId, int $tenantId): bool
    {
        if ($userId <= 0 || $tenantId <= 0) {
            return false;
        }

        return Db::name('tenant_member')
            ->alias('m')
            ->join('tenant t', 't.id = m.tenant_id')
            ->where('m.tenant_id', $tenantId)
            ->where('m.user_id', $userId)
            ->where('m.role', self::ROLE_OWNER)
            ->where('m.inviter_id', 0)
            ->where('m.status', self::STATUS_ACTIVE)
            ->whereNull('m.delete_time')
            ->where('t.disable', 0)
            ->whereNull('t.delete_time')
            ->count() > 0;
    }

    public static function rejectMembership(int $userId): void
    {
        UserTokenCache::revokeUserSessions($userId);
    }

    private static function setCurrentTenant(int $userId, int $tenantId, ?string $token = null): void
    {
        Db::name('user')->where('id', $userId)->update([
            'tenant_id' => $tenantId,
            'update_time' => time(),
        ]);

        if ($token) {
            $cache = new UserTokenCache();
            $cache->deleteUserInfo($token);
            $cache->setUserInfo($token);
        }
    }

    private static function formatTenant(array $tenant): array
    {
        $tenantId = (int)($tenant['id'] ?? $tenant['tenant_id'] ?? 0);
        return [
            'id' => $tenantId,
            'tenant_id' => $tenantId,
            'sn' => (string)($tenant['sn'] ?? ''),
            'name' => (string)($tenant['name'] ?? ''),
            'store_name' => (string)($tenant['name'] ?? ''),
            'avatar' => (string)($tenant['avatar'] ?? ''),
            'tel' => (string)($tenant['tel'] ?? ''),
            'disable' => (int)($tenant['disable'] ?? 0),
            'notes' => (string)($tenant['notes'] ?? ''),
            'role' => self::ROLE_OWNER,
            'create_time' => $tenant['create_time'] ?? '',
        ];
    }
}
