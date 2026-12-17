<?php

declare(strict_types=1);

namespace tests\unit;

use app\platformapi\controller\FileController;
use app\platformapi\validate\FileValidate;
use app\Request;
use PHPUnit\Framework\TestCase;
use think\App;
use think\Container;
use think\exception\HttpResponseException;
use think\facade\Db;

final class PlatformFolderDeletionContractTest extends TestCase
{
    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_folder_commands_do_not_send_the_legacy_delete_parameter(): void
    {
        class_alias(PlatformFolderDeletionDispatch::class, \app\platformapi\logic\FileLogic::class);
        $version = str_repeat('a', 64);
        $preview = ['folder_id' => 7, 'mode' => 'preview'];
        $confirm = ['folder_id' => 7, 'mode' => 'confirm', 'version' => $version];

        // The deployed controller requires the id scene before it reaches deletion.
        self::assertFalse((new FileValidate())->scene('id')->check($preview));
        self::assertFalse((new FileValidate())->scene('id')->check($confirm));
        self::assertSame($version, $this->submit($preview)['data']['version'] ?? null);
        self::assertSame(1, $this->submit($confirm)['code']);
        self::assertSame([
            ['id' => 7, 'mode' => 'preview', 'version' => ''],
            ['id' => 7, 'mode' => 'confirm', 'version' => $version],
        ], PlatformFolderDeletionDispatch::$commands);

        foreach ([
            ['id' => 7],
            ['id' => 7, 'mode' => 'preview'],
            ['id' => 7, 'version' => $version],
            ['id' => 7, 'folder_id' => 7, 'mode' => 'preview'],
            ['folder_id' => 7],
            ['folder_id' => 0, 'mode' => 'preview'],
            ['folder_id' => true, 'mode' => 'preview'],
            ['folder_id' => 7.0, 'mode' => 'preview'],
            ['folder_id' => 7.5, 'mode' => 'preview'],
            ['folder_id' => '4294967296', 'mode' => 'preview'],
            ['folder_id' => 7, 'mode' => true, 'version' => $version],
            ['folder_id' => 7, 'mode' => 'delete', 'version' => $version],
            ['folder_id' => 7, 'mode' => 'confirm'],
            ['folder_id' => 7, 'mode' => 'confirm', 'version' => ['invalid']],
            ['folder_id' => 7, 'mode' => 'confirm', 'version' => 'invalid'],
        ] as $payload) {
            self::assertSame(0, $this->submit($payload)['code']);
        }
        self::assertCount(2, PlatformFolderDeletionDispatch::$commands);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_preview_and_confirmation_use_the_same_folder_scope(): void
    {
        Db::execute('CREATE TEMPORARY TABLE la_file_cate (id INT PRIMARY KEY, name VARCHAR(32), pid INT, delete_time INT NULL, update_time INT NULL)');
        try {
            Db::execute('CREATE TEMPORARY TABLE la_file (id INT PRIMARY KEY, cid INT, uri VARCHAR(64), delete_time INT NULL)');
            try {
                Db::execute("INSERT INTO la_file_cate (id, name, pid) VALUES (7, '相册', 0), (8, '子目录', 7), (9, '其他目录', 0)");
                $preview = $this->submit(['folder_id' => 7, 'mode' => 'preview']);
                self::assertSame(1, $preview['code']);
                self::assertSame('相册', $preview['data']['name']);
                self::assertSame(1, $preview['data']['folder_count']);
                self::assertSame(0, $preview['data']['file_count']);
                self::assertSame(0, (int)Db::query('SELECT COUNT(*) AS total FROM la_file_cate WHERE delete_time IS NOT NULL')[0]['total']);

                $confirm = ['folder_id' => 7, 'mode' => 'confirm', 'version' => $preview['data']['version']];
                Db::execute("INSERT INTO la_file_cate (id, name, pid) VALUES (10, '新增目录', 7)");
                self::assertSame(0, $this->submit($confirm)['code']);
                self::assertSame(0, (int)Db::query('SELECT COUNT(*) AS total FROM la_file_cate WHERE delete_time IS NOT NULL')[0]['total']);

                $preview = $this->submit(['folder_id' => 7, 'mode' => 'preview']);
                $confirm['version'] = $preview['data']['version'];
                self::assertSame(1, $this->submit($confirm)['code']);
                $deleted = Db::query('SELECT id FROM la_file_cate WHERE delete_time IS NOT NULL ORDER BY id');
                self::assertSame([7, 8, 10], array_map('intval', array_column($deleted, 'id')));
            } finally {
                Db::execute('DROP TEMPORARY TABLE la_file');
            }
        } finally {
            Db::execute('DROP TEMPORARY TABLE la_file_cate');
        }
    }

    private function submit(array $payload): array
    {
        $app = Container::getInstance();
        if (!$app instanceof App) {
            $app = (new App(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR))->setEnvName('testing');
            $app->initialize();
        }
        $previousRequest = $app->make('request');
        $request = (new Request())
            ->withServer(['REQUEST_METHOD' => 'POST'])
            ->setMethod('POST')
            ->withHeader(['content-type' => 'application/json'])
            ->withInput(json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $app->instance('request', $request);
        try {
            return (new FileController($app))->delCate()->getData();
        } catch (HttpResponseException $error) {
            return $error->getResponse()->getData();
        } finally {
            $app->instance('request', $previousRequest);
        }
    }
}

final class PlatformFolderDeletionDispatch
{
    public static array $commands = [];

    public static function delCate(array $command): array
    {
        self::$commands[] = $command;
        return ['version' => str_repeat('a', 64)];
    }
}
