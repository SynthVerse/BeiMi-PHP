<?php

declare(strict_types=1);

namespace tests\unit;

use PHPUnit\Framework\TestCase;
use tests\support\IsolatedDatabaseGuard;
use think\facade\Db;

require_once __DIR__ . '/CustomerReportTestSupport.php';

/** 经真实 TCP、生产路由、JSON 过滤器及数据库会话鉴权；只写专属合成租户。 */
final class PreparationHttpWorkflowTest extends TestCase
{
    use CustomerReportTestSupport;

    private const HTTP_TENANTS = [882641, 882642];
    private const HTTP_ACTORS = [992641, 992642, 992643];
    private static $server;
    private static $log;
    private static string $baseUrl;
    private static array $httpObservations = [];
    private static $scopeLock;
    private static bool $bridgeMode = false;
    private static bool $nativeRuntimeMode = false;
    private static array $nativeRuntimePaths = [];
    private array $tokens = [];
    private int $sequence = 0;

    public static function setUpBeforeClass(): void
    {
        if (!IsolatedDatabaseGuard::acceptsConnection(Db::getConfig('connections.mysql'))) {
            throw new \RuntimeException('unsafe_preparation_http_database');
        }
        self::$scopeLock = fopen(dirname(__DIR__, 2) . '/.local/preparation-http-workflow.lock', 'c');
        if (!is_resource(self::$scopeLock) || !flock(self::$scopeLock, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('bridge_synthetic_scope_busy');
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $error);
        if ($socket === false) { throw new \RuntimeException('http_test_port_unavailable'); }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::$baseUrl = 'http://' . $address . '/api/';
        self::$log = self::$bridgeMode ? fopen(PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w') : tmpfile();
        $serverCommand = [PHP_BINARY];
        if (self::$bridgeMode) { array_push($serverCommand, '-d', 'display_errors=0', '-d', 'log_errors=0'); }
        if (self::$nativeRuntimeMode) { array_push($serverCommand, '-d', 'sys_temp_dir=' . sys_get_temp_dir()); }
        array_push($serverCommand, '-S', $address, dirname(__DIR__) . '/fixtures/preparation_http_router.php');
        self::$server = proc_open($serverCommand,
            [0 => ['pipe', 'r'], 1 => self::$log, 2 => self::$log], $pipes, dirname(__DIR__, 2),
            array_merge(getenv(), ['JXC_PREPARATION_HTTP_TEST' => '1', 'JXC_PREPARATION_HTTP_BRIDGE' => self::$bridgeMode ? '1' : '0']));
        if (!is_resource(self::$server)) { throw new \RuntimeException('http_test_server_unavailable'); }
        if (self::$nativeRuntimeMode) { self::$nativeRuntimePaths[] = sys_get_temp_dir() . '/chengxing-preparation-http-' . proc_get_status(self::$server)['pid'] . '/'; }
        fclose($pipes[0]);
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $ready = @stream_socket_client('tcp://' . $address, $errorCode, $error, 0.1);
            if ($ready !== false) { fclose($ready); return; }
            usleep(50000);
        }
        self::tearDownAfterClass();
        throw new \RuntimeException('http_test_server_start_timeout');
    }

    public static function tearDownAfterClass(): void
    {
        self::stopHttpServer();
        if (is_resource(self::$scopeLock)) { flock(self::$scopeLock, LOCK_UN); fclose(self::$scopeLock); }
        $evidence = getenv('JXC_PREPARATION_HTTP_EVIDENCE');
        if (!self::$bridgeMode && $evidence !== false && $evidence !== '') {
            file_put_contents($evidence, json_encode(['transport' => '真实本机 TCP HTTP',
                'base_url' => self::$baseUrl, 'authentication' => '生产 JxcLoginMiddleware + 数据库合成会话',
                'database' => Db::getConfig('connections.mysql.database'), 'observations' => self::$httpObservations],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }
    }

    private static function stopHttpServer(): void
    {
        if (is_resource(self::$server)) { proc_terminate(self::$server); proc_close(self::$server); }
        if (is_resource(self::$log)) { fclose(self::$log); }
        self::$server = null; self::$log = null;
    }

    protected function setUp(): void
    {
        $this->prepareCustomerReportRequestContext(self::HTTP_TENANTS[0]);
        $this->ensureCustomerReportTables();
        $root = dirname(__DIR__, 2);
        foreach (['20260907_000001_finance_preparation.sql', '20260907_000002_finance_opening.sql',
            '20260907_000003_finance_opening_details.sql', '20260907_000004_finance_business.sql',
            '20260907_000008_finance_statements.sql', '20260908_000020_finance_supplier_statements.sql',
            '20260907_000014_finance_cost.sql', '20260908_000015_finance_purchase_arrival.sql',
            '20260908_000016_finance_purchase_settlement.sql', '20261012_000002_finance_purchase_legacy_source.sql',
            '20261023_000001_master_creation_receipt.sql', '20261130_000002_finance_opening_compact.sql'] as $migration) {
            $this->runStatements($this->prepareMigration((string)file_get_contents($root . '/database/migrations/' . $migration)));
        }
        $schema = (string)file_get_contents($root . '/database/sql/jxc_phase1_schema.sql');
        foreach (['customer', 'vendor'] as $table) {
            $this->runStatements($this->authoritativeCreateTable($schema, $table));
        }
        $this->clean();
        foreach (self::HTTP_TENANTS as $tenant) {
            Db::name('tenant')->insert(['id' => $tenant, 'sn' => 'HTTP' . $tenant, 'name' => '合成 HTTP 测试门店',
                'disable' => 0, 'expired_time' => time() + 86400, 'create_time' => time(), 'update_time' => time()]);
        }
        foreach (self::HTTP_ACTORS as $offset => $actor) {
            $tenant = $offset === 2 ? self::HTTP_TENANTS[1] : self::HTTP_TENANTS[0];
            $token = bin2hex(random_bytes(16));
            $this->tokens[$actor] = $token;
            Db::name('user')->insert(['id' => $actor, 'tenant_id' => $tenant, 'sn' => $actor,
                'nickname' => '合成测试用户', 'account' => 'http-' . $actor, 'mobile' => '1390000' . substr((string)$actor, -4),
                'create_time' => time(), 'update_time' => time()]);
            Db::name('user_session')->insert(['user_id' => $actor, 'token' => $token, 'terminal' => 1,
                'expire_time' => time() + 86400, 'update_time' => time()]);
            Db::name('tenant_member')->insert(['tenant_id' => $tenant, 'user_id' => $actor, 'role' => 'owner',
                'status' => 1, 'create_time' => time(), 'update_time' => time()]);
        }
        // 与用户相同数字 ID，但拥有独立的管理员会话及身份空间。
        Db::name('tenant_admin')->insert(['id' => self::HTTP_ACTORS[0], 'tenant_id' => self::HTTP_TENANTS[0],
            'root' => 1, 'name' => '合成管理员', 'account' => 'http-admin', 'password' => 'synthetic-not-loginable',
            'login_ip' => '127.0.0.1', 'disable' => 0, 'create_time' => time(), 'update_time' => time()]);
        $this->tokens['admin'] = bin2hex(random_bytes(16));
        Db::name('tenant_admin_session')->insert(['admin_id' => self::HTTP_ACTORS[0], 'token' => $this->tokens['admin'],
            'terminal' => 1, 'expire_time' => time() + 86400, 'update_time' => time()]);
    }

    protected function tearDown(): void { $this->clean(); }

    /** 仅供显式 CLI 驱动调用，不是默认 PHPUnit 用例。 */
    public static function runFrontendHttpBridge(string $clientPath, string $nodeBinary, string $target = 'payable', array &$fixtureEvidence = []): array
    {
        if (!in_array($target, ['payable', 'expense_payable', 'receipt', 'recovery', 'account', 'inventory'], true)) {
            throw new \RuntimeException('bridge_invalid_fixture_target');
        }
        require_once dirname(__DIR__) . '/support/PreparationHttpBridgeProcess.php';
        $fixture = new self('runFrontendHttpBridge');
        $seedStarted = false;
        $bridgePeer = 0; $fixtureEvidence = [];
        self::$bridgeMode = true;
        try {
            self::setUpBeforeClass();
            // 不接管旧运行遗留或其他测试正在使用的合成资料。
            $tables = Db::query("SELECT TABLE_NAME AS table_name FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME='tenant_id'");
            foreach ($tables as $table) {
                if (Db::table($table['table_name'])->whereIn('tenant_id', self::HTTP_TENANTS)->count() > 0) {
                    throw new \RuntimeException('bridge_synthetic_scope_not_empty');
                }
            }
            if (Db::name('tenant')->whereIn('id', self::HTTP_TENANTS)->count() > 0) {
                throw new \RuntimeException('bridge_synthetic_scope_not_empty');
            }
            foreach (['user_session' => 'user_id', 'tenant_admin_session' => 'admin_id'] as $table => $column) {
                if (Db::name($table)->whereIn($column, self::HTTP_ACTORS)->count() > 0) {
                    throw new \RuntimeException('bridge_synthetic_scope_not_empty');
                }
            }
            $seedStarted = true;
            $fixture->setUp();
            $fixture->start('2026-10-17');
            if ($target === 'expense_payable') {
                $bridgePeer = $fixture->seedBridgePeer($target);
                $fixtureEvidence = ['before' => $fixture->bridgePeerState($bridgePeer), 'verified' => false];
            }
            $actors = [];
            foreach (['owner' => self::HTTP_ACTORS[0], 'peer' => self::HTTP_ACTORS[1],
                'otherStore' => self::HTTP_ACTORS[2], 'admin' => 'admin'] as $name => $actor) {
                $actors[$name] = ['actorType' => $name === 'admin' ? 'tenant_admin' : 'user',
                    'actorId' => $name === 'admin' ? self::HTTP_ACTORS[0] : $actor,
                    'tenantId' => $name === 'otherStore' ? self::HTTP_TENANTS[1] : self::HTTP_TENANTS[0],
                    'token' => $fixture->tokens[$actor]];
            }
            return \tests\support\PreparationHttpBridgeProcess::run([$nodeBinary, $clientPath], [
                'protocol' => \tests\support\PreparationHttpBridgeProcess::PROTOCOL,
                'runId' => 'preparation-development-20261024-01', 'baseUrl' => self::$baseUrl,
                'cutoffDate' => '2026-10-16', 'actors' => $actors], 120000, $nodeBinary);
        } finally {
            try {
                // 客户端已退出后先停止自己 HTTP 进程，防止迟到写入发生在清理之后。
                self::stopHttpServer();
                try {
                    if ($bridgePeer > 0) {
                        $fixtureEvidence['after'] = $fixture->bridgePeerState($bridgePeer);
                        $fixtureEvidence['verified'] = $fixtureEvidence['before'] === $fixtureEvidence['after'];
                    }
                } finally { if ($seedStarted) { $fixture->tearDown(); } }
            }
            finally { self::tearDownAfterClass(); self::$bridgeMode = false; }
        }
    }

    /** 固定原生验收CLI专用；callback与凭据仅在父进程内存中，不经argv/env/日志。 */
    public static function runNativeRuntimeFixture(callable $duringRuntime, array &$evidence = []): void
    {
        $fixture = new self('runNativeRuntimeFixture'); $seedStarted = false; $peer = 0;
        $employee = []; $member = []; $permissions = []; $privacyPaths = []; $actors = []; self::$bridgeMode = true;
        self::$nativeRuntimeMode = true; self::$nativeRuntimePaths = [app()->getRuntimePath()];
        $hash = static fn(array $row): string => hash('sha256', json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $directory = dirname(__DIR__, 2) . '/.local/final-runtime-backend-20261026/service-attempt-03';
        try {
            self::setUpBeforeClass();
            $tables = Db::query("SELECT TABLE_NAME AS table_name FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME='tenant_id'");
            foreach ($tables as $table) {
                if (Db::table($table['table_name'])->whereIn('tenant_id', self::HTTP_TENANTS)->count() > 0) {
                    throw new \RuntimeException('native_runtime_scope_not_empty');
                }
            }
            if (Db::name('tenant')->whereIn('id', self::HTTP_TENANTS)->count() > 0
                || Db::name('user_session')->whereIn('user_id', self::HTTP_ACTORS)->count() > 0
                || Db::name('tenant_admin_session')->whereIn('admin_id', self::HTTP_ACTORS)->count() > 0) {
                throw new \RuntimeException('native_runtime_scope_not_empty');
            }
            $seedStarted = true; $fixture->setUp(); $fixture->start('2026-10-17');
            $peer = $fixture->seedBridgePeer('expense_payable');
            $employee = Db::name('employee')->where('tenant_id', self::HTTP_TENANTS[0])->where('id', $peer)->find();
            $member = Db::name('tenant_member')->where('tenant_id', self::HTTP_TENANTS[0])->where('user_id', self::HTTP_ACTORS[1])->find();
            $permissions = Db::name('employee_permission')->where('tenant_id', self::HTTP_TENANTS[0])->where('employee_id', $peer)->order('id')->select()->toArray();
            $evidence = ['peerBefore' => $fixture->bridgePeerState($peer), 'employeeAllColumnsBeforeSha256' => $hash($employee),
                'memberAllColumnsBeforeSha256' => $hash($member), 'permissionRowsBeforeSha256' => $hash($permissions), 'peerRestored' => false];
            self::writeNativeRuntimeJson($directory . '/fixture-baseline.json', $evidence + ['runId' => 'preparation-development-20261024-01',
                'dispatchId' => 'takeover-20261027-native-lease-03', 'parentProcessId' => getmypid(), 'recordedAt' => gmdate('c')]);

            // 首先换成仅本轮可用的双重闸门与内存缓存router，再做只读连接自检。
            self::stopHttpServer();
            $hex = bin2hex(random_bytes(16));
            $shared = ['runId' => 'preparation-development-20261024-01', 'dispatchId' => 'takeover-20261027-native-lease-03',
                'leaseId' => substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20),
                'expiresAt' => gmdate('c', time() + 2700), 'phase' => 'prepared'];
            self::writeNativeRuntimeJson($directory . '/control.json', $shared + ['sequence' => 0]);
            self::writeNativeRuntimeJson($directory . '/state.json', $shared + ['heartbeatAt' => gmdate('c'), 'controlSequence' => 0, 'claimed' => false]);
            self::startNativeRuntimeServer();
            $actors = [];
            foreach (['owner' => self::HTTP_ACTORS[0], 'peer' => self::HTTP_ACTORS[1], 'otherStore' => self::HTTP_ACTORS[2], 'admin' => 'admin'] as $name => $actor) {
                $actors[$name] = ['actorType' => $name === 'admin' ? 'tenant_admin' : 'user',
                    'actorId' => $name === 'admin' ? self::HTTP_ACTORS[0] : $actor,
                    'tenantId' => $name === 'otherStore' ? self::HTTP_TENANTS[1] : self::HTTP_TENANTS[0], 'token' => $fixture->tokens[$actor]];
            }
            $checks = [];
            foreach ($actors as $name => $identity) {
                self::writeNativeRuntimeJson($directory . '/state.json', $shared + ['heartbeatAt' => gmdate('c'), 'controlSequence' => 0, 'claimed' => false]);
                $actor = $name === 'admin' ? 'admin' : $identity['actorId'];
                if ($name !== 'admin') {
                    $status = $fixture->ok($fixture->http('GET', 'user/store/status', [], $actor));
                    if (($status['has_store'] ?? null) !== true || (int)($status['current_store_id'] ?? 0) !== $identity['tenantId']
                        || (int)($status['current_store']['id'] ?? 0) !== $identity['tenantId']
                        || ($status['current_store']['role'] ?? null) !== ($name === 'peer' ? 'member' : 'owner')) {
                        throw new \RuntimeException('native_runtime_store_selfcheck_failed');
                    }
                    $checks[] = ['id' => $name . '-store-status', 'passed' => true];
                }
                $guide = $fixture->ok($fixture->http('GET', 'finance/opening/guide', [], $actor));
                if ((int)$guide['tenant_id'] !== $identity['tenantId'] || (int)$guide['operator_id'] !== $identity['actorId']
                    || $guide['actor_type'] !== $identity['actorType']) { throw new \RuntimeException('native_runtime_identity_selfcheck_failed'); }
                if (in_array($name, ['owner', 'peer'], true)
                    && (($guide['mode'] ?? '') !== 'carryover' || ($guide['opening']['activation_date'] ?? '') !== '2026-10-17')) {
                    throw new \RuntimeException('native_runtime_opening_selfcheck_failed');
                }
                $checks[] = ['id' => $name . '-guide-identity', 'passed' => true];
            }
            $blocked = $fixture->http('POST', 'finance/opening/guide/evidence/save', [], self::HTTP_ACTORS[0]);
            if (($blocked['code'] ?? null) !== 0 || ($blocked['msg'] ?? '') !== 'runtime_gate_closed') { throw new \RuntimeException('native_runtime_gate_selfcheck_failed'); }
            $checks[] = ['id' => 'direct-php-write-gate-closed', 'passed' => true];
            $book = Db::name('finance_opening_book')->where('tenant_id', self::HTTP_TENANTS[0])->find();
            if ((int)($book['tenant_id'] ?? 0) !== self::HTTP_TENANTS[0] || (int)($book['version'] ?? 0) < 1 || ($book['status'] ?? '') !== 'draft') {
                throw new \RuntimeException('native_runtime_book_scope_failed');
            }
            $checks[] = ['id' => 'opening-book-tenant-primary-key', 'passed' => true];
            $evidence['readOnlyChecks'] = $checks;
            $evidence['runtimeScope'] = ['primaryTenantId' => self::HTTP_TENANTS[0], 'boundaryTenantId' => self::HTTP_TENANTS[1],
                'openingBookTenantId' => (int)$book['tenant_id'], 'initialOpeningVersion' => (int)$book['version'],
                'openingStatus' => $book['status'] ?? '', 'activationDate' => '2026-10-17', 'cutoffDate' => '2026-10-16',
                'preparationCategories' => ['account', 'inventory', 'payment', 'receipt', 'recovery']];
            $privacyPaths = self::$nativeRuntimePaths;
            $duringRuntime(['protocol' => 'chengxing-preparation-native-runtime/v1', 'runId' => $shared['runId'], 'dispatchId' => $shared['dispatchId'],
                'upstreamBaseUrl' => self::$baseUrl, 'actors' => $actors], $checks, $evidence['peerBefore'], $evidence['runtimeScope'],
                $privacyPaths);
        } finally {
            // callback先关闭Node及在途代理；随后停PHP，最后恢复资料、清理和释放锁。
            self::stopHttpServer();
            try {
                if ($peer > 0 && $employee !== []) {
                    Db::name('employee')->where('tenant_id', self::HTTP_TENANTS[0])->where('bind_user_id', self::HTTP_ACTORS[1])->where('id', '<>', $peer)->update(['bind_user_id' => 0]);
                    $query = Db::name('employee')->where('tenant_id', self::HTTP_TENANTS[0])->where('id', $peer);
                    if ($query->find()) { $query->update($employee); } else { Db::name('employee')->insert($employee); }
                    $query = Db::name('tenant_member')->where('tenant_id', self::HTTP_TENANTS[0])->where('user_id', self::HTTP_ACTORS[1]);
                    if ($query->find()) { $query->update($member); } else { Db::name('tenant_member')->insert($member); }
                    Db::name('employee_permission')->where('tenant_id', self::HTTP_TENANTS[0])->where('employee_id', $peer)->delete();
                    if ($permissions !== []) { Db::name('employee_permission')->insertAll($permissions); }
                    $evidence['peerAfter'] = $fixture->bridgePeerState($peer);
                    $evidence['employeeAllColumnsAfterSha256'] = $hash(Db::name('employee')->where('tenant_id', self::HTTP_TENANTS[0])->where('id', $peer)->find());
                    $evidence['memberAllColumnsAfterSha256'] = $hash(Db::name('tenant_member')->where('tenant_id', self::HTTP_TENANTS[0])->where('user_id', self::HTTP_ACTORS[1])->find());
                    $evidence['permissionRowsAfterSha256'] = $hash(Db::name('employee_permission')->where('tenant_id', self::HTTP_TENANTS[0])->where('employee_id', $peer)->order('id')->select()->toArray());
                    $evidence['peerRestored'] = $evidence['peerBefore'] === $evidence['peerAfter']
                        && $evidence['employeeAllColumnsBeforeSha256'] === $evidence['employeeAllColumnsAfterSha256']
                        && $evidence['memberAllColumnsBeforeSha256'] === $evidence['memberAllColumnsAfterSha256']
                        && $evidence['permissionRowsBeforeSha256'] === $evidence['permissionRowsAfterSha256'];
                }
            } finally {
                try {
                    $evidence['credentialFilesAfterStopChecked'] = \tests\support\PreparationNativeRuntimePrivacy::assertNoCredentialFiles(self::$nativeRuntimePaths, array_values($fixture->tokens));
                } finally {
                    try { if ($seedStarted) { $fixture->tearDown(); } }
                    finally { self::tearDownAfterClass(); self::$bridgeMode = false; self::$nativeRuntimeMode = false; self::$nativeRuntimePaths = []; }
                }
            }
        }
    }

    public static function writeNativeRuntimeJson(string $path, array $value): void
    {
        $temporary = $path . '.tmp';
        if (file_put_contents($temporary, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) === false
            || !rename($temporary, $path)) { throw new \RuntimeException('native_runtime_state_write_failed'); }
    }

    private static function startNativeRuntimeServer(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) { throw new \RuntimeException('native_runtime_port_failed'); }
        $address = stream_socket_get_name($socket, false); fclose($socket);
        self::$baseUrl = 'http://' . $address . '/api/';
        self::$log = fopen(PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w');
        self::$server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), '-S', $address,
            dirname(__DIR__) . '/fixtures/preparation_native_runtime_router.php'],
            [0 => ['pipe', 'r'], 1 => self::$log, 2 => self::$log], $pipes, dirname(__DIR__, 2),
            array_merge(getenv(), ['JXC_PREPARATION_HTTP_TEST' => '1', 'JXC_PREPARATION_HTTP_BRIDGE' => '1']));
        if (!is_resource(self::$server)) { throw new \RuntimeException('native_runtime_server_failed'); }
        self::$nativeRuntimePaths[] = sys_get_temp_dir() . '/chengxing-preparation-native-' . proc_get_status(self::$server)['pid'] . '/';
        fclose($pipes[0]);
        for ($i = 0; $i < 100; $i++) {
            $connection = @stream_socket_client('tcp://' . $address, $code, $message, 0.1);
            if ($connection !== false) { fclose($connection); return; }
            usleep(50000);
        }
        throw new \RuntimeException('native_runtime_server_timeout');
    }

    public function test_missing_expired_and_removed_member_sessions_cannot_read_receipts(): void
    {
        $query = ['kind' => 'customer', 'idempotency_key' => 'never-sent'];
        self::assertSame(0, $this->http('GET', 'master-data/creation/result', $query, null)['code']);
        Db::name('user_session')->where('user_id', self::HTTP_ACTORS[0])->update(['expire_time' => time() - 1]);
        self::assertSame(-1, $this->http('GET', 'master-data/creation/result', $query)['code']);
        Db::name('tenant_member')->where('user_id', self::HTTP_ACTORS[1])->update(['status' => 0]);
        $removed = $this->http('GET', 'master-data/creation/result', $query, self::HTTP_ACTORS[1]);
        self::assertSame(0, $removed['code']);
        self::assertSame('STORE_REQUIRED', $removed['error_code']);
    }

    public function test_customer_full_form_replays_and_its_receipt_isolated_by_actor_type_actor_and_store(): void
    {
        $payload = $this->customer('customer-full-form');
        $first = $this->ok($this->http('POST', 'customer/add', $payload));
        self::assertSame($first, $this->ok($this->http('POST', 'customer/add', $payload)));
        self::assertSame('完整备注', $first['remark']);
        $query = ['kind' => 'customer', 'idempotency_key' => $payload['idempotency_key']];
        self::assertSame($first, $this->ok($this->http('GET', 'master-data/creation/result', $query))['result']);
        foreach ([self::HTTP_ACTORS[2], 'admin'] as $actor) {
            $unknown = $this->ok($this->http('GET', 'master-data/creation/result', $query, $actor));
            self::assertSame('unknown', $unknown['state']); self::assertNull($unknown['result']);
        }
        self::assertSame(0, $this->http('POST', 'customer/add', array_replace($payload, ['remark' => '变更备注']))['code']);
        self::assertSame(1, Db::name('customer')->where('tenant_id', self::HTTP_TENANTS[0])->count());
    }

    public function test_customer_family_creates_and_replays_one_receipt_for_the_whole_store_scoped_result(): void
    {
        $payload = $this->customer('family') + ['children' => [
            ['customer_name' => ' 东店 '], ['customer_name' => '西店'],
        ]];
        $first = $this->ok($this->http('POST', 'customer/add', $payload));
        self::assertSame(2, $first['children_count']);
        self::assertEqualsCanonicalizing(['东店', '西店'], array_column($first['children'], 'customer_name'));
        foreach ($first['children'] as $child) {
            self::assertSame($first['id'], $child['parent_id']);
            self::assertSame(self::HTTP_TENANTS[0], $child['tenant_id']);
            self::assertSame('store', $child['customer_type']);
        }
        self::assertSame(2, (int)Db::name('customer')->where('id', $first['id'])->value('children_count'));
        self::assertSame($first, $this->ok($this->http('POST', 'customer/add', $payload)));
        $query = ['kind' => 'customer', 'idempotency_key' => 'family', 'expected_tenant_id' => self::HTTP_TENANTS[0]];
        self::assertSame($first, $this->ok($this->http('GET', 'master-data/creation/result', $query))['result']);
        $payload['children'][1]['customer_name'] = '南店';
        self::assertSame(0, $this->http('POST', 'customer/add', $payload)['code']);
        self::assertSame(3, Db::name('customer')->where('tenant_id', self::HTTP_TENANTS[0])->count());
        self::assertSame(1, Db::name('master_creation_receipt')->where('tenant_id', self::HTTP_TENANTS[0])->count());
        self::assertSame(0, $this->http('POST', 'customer/add', $payload, self::HTTP_ACTORS[2])['code']);
        $payload['expected_tenant_id'] = self::HTTP_TENANTS[1];
        $other = $this->ok($this->http('POST', 'customer/add', $payload, self::HTTP_ACTORS[2]));
        self::assertNotSame($first['id'], $other['id']);
        self::assertSame(2, $other['children_count']);
    }

    public function test_customer_family_rejects_invalid_children_at_their_input_position_and_rolls_back_names(): void
    {
        $tenant = self::HTTP_TENANTS[0];
        $existing = $this->ok($this->http('POST', 'customer/add', array_replace($this->customer('existing'),
            ['customer_name' => '已有客户', 'is_disabled' => 1])));
        $payload = $this->customer('check-family') + ['children' => [['customer_name' => '东店'], ['customer_name' => '西店']]];
        $second = 'children.1.customer_name';
        foreach ([
            ['customer_name' => '　 '], ['customer_name' => ' 东店 '], ['customer_name' => '已有客户'],
            ['customer_name' => 'HTTP 主客户'], ['customer_name' => str_repeat('字', 21)],
            ['customer_name' => '西店', 'parent_id' => $existing['id']],
            ['customer_name' => '西店', 'children' => []],
            ['customer_name' => '西店', 'history_records' => [['amount' => '1.00']]],
            ['customer_name' => ['无效']], '西店',
        ] as $row) {
            $invalid = $payload;
            $invalid['children'][1] = $row;
            $response = $this->http('POST', 'customer/add', $invalid);
            self::assertSame(0, $response['code']);
            self::assertNotEmpty($response['data']['field_errors'][$second] ?? null, $response['msg']);
        }
        foreach ([' ', '已有客户', str_repeat('字', 21)] as $name) {
            $response = $this->http('POST', 'customer/add', array_replace($payload, ['customer_name' => $name]));
            self::assertNotEmpty($response['data']['field_errors']['customer_name'] ?? null, $response['msg']);
        }
        foreach ([
            ['customer_type' => 'store', 'parent_id' => $existing['id']], ['parent_id' => $existing['id']],
            ['is_disabled' => 1], ['children' => '东店'], ['children' => array_fill(0, 51, ['customer_name' => '东店'])],
        ] as $change) {
            $response = $this->http('POST', 'customer/add', array_replace($payload, $change));
            self::assertNotEmpty($response['data']['field_errors']['children'] ?? null, $response['msg']);
        }
        foreach (['idempotency_key', 'expected_tenant_id'] as $field) {
            $invalid = $payload;
            unset($invalid[$field]);
            self::assertSame(0, $this->http('POST', 'customer/add', $invalid)['code']);
        }
        self::assertSame(1, Db::name('customer')->where('tenant_id', $tenant)->count());
        $query = ['kind' => 'customer', 'idempotency_key' => 'check-family'];
        self::assertSame('unknown', $this->ok($this->http('GET', 'master-data/creation/result', $query))['state']);
        $payload['children'][1]['customer_name'] = str_repeat('字', 20);
        $saved = $this->ok($this->http('POST', 'customer/add', $payload));
        self::assertSame(2, $saved['children_count']);
    }

    public function test_only_the_store_creator_can_use_miniapp_business_and_opening(): void
    {
        $owner = self::HTTP_ACTORS[0];
        $other = self::HTTP_ACTORS[1];
        $member = Db::name('tenant_member')->where('tenant_id', self::HTTP_TENANTS[0])->where('user_id', $other);
        $opening = $this->ok($this->http('GET', 'finance/opening', [], $owner));
        $keys = array_column($opening['categories'], 'key');
        self::assertSame(['inventory','payment','receipt','recovery'], $keys);
        self::assertArrayHasKey('payment:expense_payable', $this->openingCards($opening['categories']));
        self::assertNotContains('salary', $keys);
        self::assertNotContains('reimbursement', $keys);
        self::assertSame(0, $this->http('GET', 'finance/opening/subjects', ['category' => 'reimbursement'], $owner)['code']);
        $catalog = $this->ok($this->http('GET', 'finance/business/catalog', [], $owner));
        self::assertStringNotContainsString('salary_payment', json_encode($catalog));
        foreach (['member', 'admin', 'owner'] as $role) {
            $member->update(['role' => $role, 'inviter_id' => $owner, 'status' => 1]);
            $read = $this->http('GET', 'finance/workbench', [], $other);
            self::assertSame('STORE_REQUIRED', $read['error_code']);
            $read = $this->http('GET', 'finance/opening/guide', [], $other);
            self::assertSame('STORE_REQUIRED', $read['error_code']);
            $history = $this->http('POST', 'finance/history/preview', ['category' => 'receivable', 'subject_id' => 1], $other);
            self::assertSame('STORE_REQUIRED', $history['error_code']);
            $write = $this->http('POST', 'customer/add', $this->customer('denied-operator-' . $role), $other);
            self::assertSame('STORE_REQUIRED', $write['error_code']);
        }
        $this->ok($this->http('GET', 'finance/workbench', [], 'admin'));
        self::assertSame(0, Db::name('customer')->where('tenant_id', self::HTTP_TENANTS[0])->count());
    }

    public function test_unknown_lookup_is_read_only_and_changed_store_cannot_replay_original_creation(): void
    {
        $query = ['kind' => 'supplier', 'idempotency_key' => 'unsent-supplier', 'expected_tenant_id' => self::HTTP_TENANTS[0]];
        self::assertSame('unknown', $this->ok($this->http('GET', 'master-data/creation/result', $query))['state']);
        self::assertSame(0, Db::name('master_creation_receipt')->whereIn('tenant_id', self::HTTP_TENANTS)->count());
        self::assertSame(0, $this->http('GET', 'master-data/creation/result', $query, self::HTTP_ACTORS[2])['code']);
        self::assertSame(0, $this->http('POST', 'customer/add', $this->customer('wrong-store'), self::HTTP_ACTORS[2])['code']);
    }

    public function test_customer_add_detail_and_creation_result_expose_current_tenant_without_cross_store_reads(): void
    {
        $payload = $this->customer('customer-tenant-identity');
        $created = $this->ok($this->http('POST', 'customer/add', $payload));
        $detail = $this->ok($this->http('GET', 'customer/detail', [
            'id' => $created['id'], 'expected_tenant_id' => self::HTTP_TENANTS[0],
        ]));
        $query = ['kind' => 'customer', 'idempotency_key' => $payload['idempotency_key'],
            'expected_tenant_id' => self::HTTP_TENANTS[0]];
        $receipt = $this->ok($this->http('GET', 'master-data/creation/result', $query));
        self::assertSame('succeeded', $receipt['state']);
        foreach ([$created, $detail, $receipt['result']] as $customer) {
            self::assertSame(self::HTTP_TENANTS[0], $customer['tenant_id'] ?? null);
            self::assertSame($created['id'], $customer['id']);
            self::assertSame('customer', $customer['customer_type']);
            self::assertSame('enabled', $customer['status']);
        }
        self::assertSame([], $this->ok($this->http('GET', 'customer/detail', [
            'id' => $created['id'], 'expected_tenant_id' => self::HTTP_TENANTS[1],
        ], self::HTTP_ACTORS[2])));
        $otherReceipt = $this->ok($this->http('GET', 'master-data/creation/result',
            array_replace($query, ['expected_tenant_id' => self::HTTP_TENANTS[1]]), self::HTTP_ACTORS[2]));
        self::assertSame('unknown', $otherReceipt['state']);
        self::assertNull($otherReceipt['result']);
    }

    public function test_daily_history_http_route_saves_debt_and_blocks_another_store(): void
    {
        $tenant = self::HTTP_TENANTS[0];
        Db::transaction(static fn() => \app\common\service\jxc\StoreFinanceStart::initialize($tenant, time(), self::HTTP_ACTORS[0]));
        $customer = $this->ok($this->http('POST', 'customer/add', $this->customer('daily-history-http')));
        $input = ['category' => 'receivable', 'subject_id' => $customer['id'], 'mode' => 'opening', 'amount' => '1000.00'];
        foreach (['0', '-1'] as $amount) {
            $invalid = array_replace($input, ['mode' => 'append', 'amount' => $amount]);
            self::assertSame(0, $this->http('POST', 'finance/history/preview', $invalid)['code']);
        }
        $preview = $this->ok($this->http('POST', 'finance/history/preview', $input));
        self::assertTrue($preview['can_confirm']);
        $command = $input + [
            'expected_tenant_id' => $tenant, 'idempotency_key' => 'daily-history-http-confirm',
            'preview_version' => $preview['preview_version'],
        ];
        $saved = $this->ok($this->http('POST', 'finance/history/confirm', $command));
        self::assertSame($saved, $this->ok($this->http('POST', 'finance/history/confirm', $command)));
        self::assertSame(0, $this->http('POST', 'finance/history/confirm', $command, self::HTTP_ACTORS[2])['code']);
        self::assertSame('1000.00', $saved['recorded_amount']);
        $filter = ['category' => 'receivable', 'subject_id' => $customer['id']];
        $listed = $this->ok($this->http('GET', 'finance/history/list', $filter));
        self::assertSame('1000.00', $listed['recorded_amount']);
        self::assertSame('HTTP 主客户', $listed['subject_name']);
        self::assertSame(0, $this->http('GET', 'finance/history/list', $filter, self::HTTP_ACTORS[2])['code']);
        $balance = $this->ok($this->http('GET', 'finance/business/customerBalanceDetail', ['customer_id' => $customer['id']]));
        self::assertSame('1000.00', $balance['balances']['receivable']);
        self::assertCount(1, $balance['sources']);
    }

    public function test_product_detail_http_reads_history_stock_created_with_the_product(): void
    {
        $tenant = self::HTTP_TENANTS[0];
        Db::transaction(static fn() => \app\common\service\jxc\StoreFinanceStart::initialize($tenant, time(), self::HTTP_ACTORS[0]));
        $unit = (int)Db::name('goods_unit')->insertGetId(['tenant_id' => $tenant, 'name' => '斤', 'status' => 1]);
        $warehouse = (int)Db::name('warehouse')->insertGetId(['tenant_id' => $tenant, 'name' => 'HTTP骨干验收仓']);
        $input = [
            'name' => '草鱼', 'units' => '斤', 'unit_id' => $unit, 'price' => '8.50', 'expected_tenant_id' => $tenant,
            'idempotency_key' => 'daily-history-http-stock',
            'history_records' => [['sku_key' => '__default__', 'warehouse_id' => $warehouse, 'amount' => '100.0000', 'cost_total' => '600.00']],
        ];
        $created = $this->ok($this->http('POST', 'goods/add', $input));
        self::assertTrue($created['history_saved']);
        $query = ['id' => $created['id'], 'warehouse_id' => $warehouse];
        $summary = $this->ok($this->http('GET', 'goods/operations', $query));
        self::assertSame('100.0000', $summary['stock']['available']);
        self::assertSame('6.00', $summary['prices']['average']['price']);
        $stock = $this->ok($this->http('GET', 'goods/operation-records', $query + ['kind' => 'stock']));
        self::assertSame('history_inventory', $stock['rows'][0]['source_type']);
        self::assertSame(0, $this->http('GET', 'goods/operations', $query, self::HTTP_ACTORS[2])['code']);
    }

    public function test_supplier_original_success_survives_disable_delete_and_rejects_changed_full_payload(): void
    {
        $payload = ['idempotency_key' => 'http-supplier', 'expected_tenant_id' => self::HTTP_TENANTS[0],
            'supplier_name' => 'HTTP 供应商', 'contact' => '供应商联系人', 'phone' => '13800006412',
            'address' => '原地址', 'remark' => '完整供应商说明', 'is_disabled' => 0];
        $first = $this->ok($this->http('POST', 'supplier/add', $payload));
        self::assertSame($first, $this->ok($this->http('POST', 'supplier/add', $payload)));
        self::assertSame(0, $this->http('POST', 'supplier/add', array_replace($payload, ['address' => '另一地址']))['code']);
        $this->ok($this->http('POST', 'supplier/edit', array_replace($payload, ['id' => $first['id'], 'is_disabled' => 1])));
        self::assertSame($first, $this->ok($this->http('POST', 'supplier/add', $payload)));
        $this->ok($this->http('DELETE', 'supplier/del', ['id' => $first['id']]));
        $receipt = $this->ok($this->http('GET', 'master-data/creation/result', ['kind' => 'supplier', 'idempotency_key' => 'http-supplier']));
        self::assertSame('succeeded', $receipt['state']); self::assertSame($first, $receipt['result']);
        self::assertSame($first, $this->ok($this->http('POST', 'supplier/add', $payload)));
        self::assertSame(0, Db::name('vendor')->where('tenant_id', self::HTTP_TENANTS[0])->count());
    }

    public function test_retired_preparation_and_workforce_writes_are_no_longer_routed(): void
    {
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'header' => "Content-Type: application/json\r\ntoken: " . $this->tokens[self::HTTP_ACTORS[0]],
            'content' => '{}', 'ignore_errors' => true, 'timeout' => 15,
        ]]);
        foreach (['finance/preparation/save', 'finance/opening/start', 'finance/opening/operate',
            'finance/opening/item/save', 'finance/opening/confirm', 'jxc/workforce/employee/save'] as $path) {
            $body = @file_get_contents(self::$baseUrl . $path, false, $context);
            self::assertNotFalse($body, 'HTTP 未返回：' . $path);
            self::assertMatchesRegularExpression('~^HTTP/[0-9.]+ (404|405)\b~', $http_response_header[0] ?? '', $path);
        }
        self::assertSame(0, Db::name('finance_setup_action')->whereIn('tenant_id', self::HTTP_TENANTS)->count());
    }

    private function start(string $activationDate = '2026-09-01'): array
    {
        return $this->ok($this->http('POST', 'finance/opening/start', $this->command(0) +
            ['mode' => 'carryover', 'activation_date' => $activationDate]));
    }

    public function test_daily_account_can_be_replayed_and_removed_within_its_store(): void
    {
        $tenant = self::HTTP_TENANTS[0];
        Db::transaction(static fn() => \app\common\service\jxc\StoreFinanceStart::initialize($tenant, time(), self::HTTP_ACTORS[0]));
        $command = $this->command(0) + ['id' => 0, 'name' => '门店现金', 'account_type' => 'cash', 'is_enabled' => 1];
        $account = $this->ok($this->http('POST', 'finance/accounts/save', $command));
        self::assertSame($account, $this->ok($this->http('POST', 'finance/accounts/save', $command)));
        self::assertSame(0, $this->http('POST', 'finance/accounts/save', $command, self::HTTP_ACTORS[2])['code']);
        $accounts = $this->ok($this->http('GET', 'finance/accounts'));
        self::assertSame([(int)$account['id']], array_column($accounts['lists'], 'id'));
        self::assertFalse($accounts['lists'][0]['has_opening_draft']);
        $this->ok($this->http('POST', 'finance/accounts/remove', $this->command((int)$account['version']) + ['id' => $account['id']]));
        self::assertSame([], $this->ok($this->http('GET', 'finance/accounts'))['lists']);
    }

    private function seedBridgePeer(string $target): int
    {
        $peer = self::HTTP_ACTORS[1];
        Db::name('tenant_member')->where('tenant_id', self::HTTP_TENANTS[0])->where('user_id', $peer)->update(['role' => 'member']);
        $permissions = match ($target) {
            'expense_payable' => ['finance.opening.prepare'],
            default => throw new \RuntimeException('bridge_invalid_fixture_target'),
        };
        $id = $this->grant($peer, $permissions);
        $mobile = Db::name('user')->where('tenant_id', self::HTTP_TENANTS[0])->where('id', $peer)->value('mobile');
        if (!is_string($mobile) || !preg_match('/^1[0-9]{10}$/D', $mobile)) { throw new \RuntimeException('bridge_peer_fixture_invalid'); }
        Db::name('employee')->where('tenant_id', self::HTTP_TENANTS[0])->where('id', $id)->update(['mobile' => $mobile]);
        return $id;
    }

    private function bridgePeerState(int $id): array
    {
        $tenant = self::HTTP_TENANTS[0]; $peer = self::HTTP_ACTORS[1];
        $employee = Db::name('employee')->where('tenant_id', $tenant)->where('id', $id)->find();
        $bound = Db::name('employee')->where('tenant_id', $tenant)->where('bind_user_id', $peer)->count();
        $role = Db::name('tenant_member')->where('tenant_id', $tenant)->where('user_id', $peer)->value('role');
        if (!$employee || (int)$employee['bind_user_id'] !== $peer || $bound !== 1 || $role !== 'member'
            || !is_string($employee['mobile']) || !preg_match('/^1[0-9]{10}$/D', $employee['mobile'])) {
            throw new \RuntimeException('bridge_peer_fixture_invalid');
        }
        $permissions = Db::name('employee_permission')->where('tenant_id', $tenant)->where('employee_id', $id)->column('permission_key');
        sort($permissions); unset($employee['update_time']); ksort($employee);
        return ['tenantId' => $tenant, 'employeeId' => $id, 'boundActorId' => $peer, 'memberRole' => $role,
            'mobilePresent' => true, 'employeeDataSha256' => hash('sha256', json_encode($employee, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
            'permissionKeys' => $permissions];
    }

    private function grant(int $actor, array $permissions): int
    {
        $employee = (int)Db::name('employee')->insertGetId(['tenant_id' => self::HTTP_TENANTS[0], 'name' => '合成员工',
            'mobile' => '13900006414', 'bind_user_id' => $actor, 'is_enabled' => 1, 'create_time' => time(), 'update_time' => time()]);
        foreach ($permissions as $permission) {
            Db::name('employee_permission')->insert(['tenant_id' => self::HTTP_TENANTS[0], 'employee_id' => $employee,
                'permission_key' => $permission, 'create_time' => time()]);
        }
        return $employee;
    }

    private function customer(string $key): array
    {
        return ['idempotency_key' => $key, 'expected_tenant_id' => self::HTTP_TENANTS[0], 'customer_name' => 'HTTP 主客户',
            'customer_type' => 'customer', 'parent_id' => 0, 'contact' => '联系人', 'phone' => '13800006411',
            'address' => '合成地址', 'remark' => '完整备注', 'is_disabled' => 0];
    }

    private function command(int $version): array
    {
        return ['expected_tenant_id' => self::HTTP_TENANTS[0], 'expected_version' => $version,
            'idempotency_key' => 'preparation-http-command-' . ++$this->sequence];
    }

    private function ok(array $response): array
    {
        self::assertSame(1, $response['code'] ?? null, json_encode($response, JSON_UNESCAPED_UNICODE));
        return $response['data'];
    }

    /** 按当前 entry_type 查找用途卡，响应本身始终保留六类公共结构。 */
    private function openingCards(array $groups): array
    {
        $cards=[];
        foreach ($groups as $group) { foreach ($group['variants'] ?? [$group] as $card) { $cards[$card['entry_type'] ?? $card['key']]=$card; } }
        return $cards;
    }
    private function openingEntryType(string $purpose): string
    {
        return ['receivable'=>'receipt','payable'=>'payment:supplier_payable','expense_payable'=>'payment:expense_payable','equipment'=>'payment:equipment','loan'=>'payment:loan',
            'customer_refund'=>'refund:out:sales','supplier_refund'=>'refund:in:purchase','expense_refund'=>'refund:in:expense','equipment_refund'=>'refund:in:equipment'][$purpose] ?? $purpose;
    }

    private function http(string $method, string $path, array $payload = [], $actor = self::HTTP_ACTORS[0]): array
    {
        if (str_starts_with($path, 'finance/opening') && isset($payload['category'])) {
            $entryType=$payload['entry_type'] ?? $this->openingEntryType($payload['category']);
            $payload['category']=explode(':',$entryType)[0]; $payload['entry_type']=$entryType;
        }
        $url = self::$baseUrl . $path;
        $headers = ['Content-Type: application/json'];
        if ($actor !== null) { $headers[] = 'token: ' . $this->tokens[$actor]; }
        $queryRequest = in_array($method, ['GET', 'DELETE'], true);
        if ($queryRequest) { $url .= '?' . http_build_query($payload); }
        $body = @file_get_contents($url, false, stream_context_create(['http' => ['method' => $method,
            'header' => implode("\r\n", $headers), 'content' => $queryRequest ? '' : json_encode($payload, JSON_THROW_ON_ERROR),
            'ignore_errors' => true, 'timeout' => 15]]));
        self::assertNotFalse($body, 'HTTP 请求未返回');
        $decoded = json_decode($body, true);
        self::assertIsArray($decoded, 'HTTP 返回非 JSON，状态：' . ($http_response_header[0] ?? 'unknown'));
        self::$httpObservations[] = ['test' => $this->getName(false), 'method' => $method, 'path' => '/api/' . $path,
            'status' => $http_response_header[0] ?? 'unknown', 'code' => $decoded['code'] ?? null,
            'actor' => $actor === null ? 'anonymous' : ($actor === 'admin' ? 'tenant_admin:' . self::HTTP_ACTORS[0] : 'user:' . $actor),
            'expected_tenant_id' => $payload['expected_tenant_id'] ?? null, 'expected_version' => $payload['expected_version'] ?? null];
        return $decoded;
    }

    private function clean(): void
    {
        $tables = Db::query("SELECT TABLE_NAME AS table_name FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME='tenant_id'");
        foreach ($tables as $table) { Db::table($table['table_name'])->whereIn('tenant_id', self::HTTP_TENANTS)->delete(); }
        foreach (['user_session', 'tenant_admin_session'] as $table) {
            Db::name($table)->whereIn($table === 'user_session' ? 'user_id' : 'admin_id', self::HTTP_ACTORS)->delete();
        }
        Db::name('tenant')->whereIn('id', self::HTTP_TENANTS)->delete();
    }
}
