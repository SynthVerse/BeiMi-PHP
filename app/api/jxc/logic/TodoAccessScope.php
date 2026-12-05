<?php

declare(strict_types=1);

namespace app\api\jxc\logic;

/** 统一待办的范围绑定当前门店及操作身份。 */
final class TodoAccessScope
{
    /** @return array{tenant_id:int,operator_id:int,identity:string,owner:bool} */
    public static function snapshot(): array
    {
        unset(request()->todoAccessScope);
        return [
            'tenant_id' => FinanceAccess::tenant(),
            'operator_id' => FinanceAccess::operator(),
            'identity' => FinanceAccess::userIdentity() ? 'user' : 'tenant_admin',
            'owner' => FinanceAccess::owner(),
        ];
    }

    /** @param array{tenant_id:int,operator_id:int,identity:string,owner:bool} $snapshot */
    public static function version(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_SLASHES));
    }

    /** @param array{tenant_id:int,operator_id:int,identity:string,owner:bool} $snapshot */
    public static function activate(array $snapshot): void
    {
        request()->todoAccessScope = $snapshot;
    }
}
