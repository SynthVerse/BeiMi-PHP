> **旧副本提示**：本文件位于 `ChengXing-PHP/docs/`，可能落后于权威根目录文档。请优先查看 `E:\object\ChengXing\docs\performance-baseline.md`，后续仅按需同步关键提示。

# ChengXing JXC 性能基准

## 测试环境

| 项目       | 值                  |
|------------|---------------------|
| 操作系统   | Windows 25H2        |
| PHP 版本   | 8.2.x               |
| MySQL 版本 | 8.4.x               |
| Web 服务器 | PHP Built-in (8787) |
| CPU        | _待填写_            |
| 内存       | _待填写_            |
| 磁盘       | _待填写_            |

## 基准目标值

| 场景            | 指标       | 目标值     | 说明                       |
|-----------------|------------|------------|----------------------------|
| 列表查询        | P50        | ≤ 80ms     | 100 条数据，分页查询       |
| 列表查询        | P95        | ≤ 200ms    |                            |
| 列表查询        | P99        | ≤ 500ms    |                            |
| 列表查询        | 平均       | ≤ 120ms    |                            |
| 批量创建订单    | P50        | ≤ 150ms    | 每单 1-3 商品行            |
| 批量创建订单    | P95        | ≤ 400ms    |                            |
| 批量创建订单    | P99        | ≤ 800ms    |                            |
| 批量创建订单    | 吞吐量     | ≥ 5 req/s  | 连续创建                   |
| 并发支付        | 成功率     | 100%       | 5 并发                     |
| 并发支付        | 最慢       | ≤ 1000ms   |                            |

## 测试结果

### 场景 1: 列表查询

- 测试日期: _待填写_
- 预创建数据量: 100 条客户
- 查询次数: 50

| 指标  | 值       |
|-------|----------|
| P50   | _待填写_ |
| P95   | _待填写_ |
| P99   | _待填写_ |
| 平均  | _待填写_ |
| 最小  | _待填写_ |
| 最大  | _待填写_ |

### 场景 2: 批量创建订单

- 测试日期: _待填写_
- 创建次数: 50 单
- 每单商品行: 1-3

| 指标     | 值       |
|----------|----------|
| P50      | _待填写_ |
| P95      | _待填写_ |
| P99      | _待填写_ |
| 平均     | _待填写_ |
| 吞吐量   | _待填写_ |
| 成功率   | _待填写_ |

### 场景 3: 并发支付

- 测试日期: _待填写_
- 并发数: 5

| 指标     | 值       |
|----------|----------|
| 成功率   | _待填写_ |
| 最快     | _待填写_ |
| 最慢     | _待填写_ |
| P50      | _待填写_ |
| P95      | _待填写_ |
| P99      | _待填写_ |

## 优化建议

### 数据库层

1. **索引优化**: 确保 `customer_name`、`phone`、`created_at` 等高频查询字段有索引
2. **查询优化**: 列表查询避免 `SELECT *`，只查询必要字段
3. **连接池**: 检查 MySQL 连接池配置，避免频繁建连

### 应用层

1. **缓存策略**: 对不常变更的数据（如单位、仓库列表）启用 Redis 缓存
2. **批量操作**: 批量创建场景考虑使用数据库批量插入替代逐条插入
3. **事务粒度**: 检查订单创建事务粒度，避免长事务阻塞

### 并发层

1. **锁策略**: 并发支付场景检查 `order_receivable` 更新是否使用行锁
2. **幂等性**: 支付接口应支持幂等，防止重复扣款
3. **队列化**: 高并发写操作考虑使用消息队列异步处理

### 运行方式

```bash
# 运行全部场景
C:\Users\ASUS\AppData\Local\Programs\PHP\8.2\php.exe e:\object\ChengXing\ChengXing-PHP\tests\load_test.php

# 运行单个场景
C:\Users\ASUS\AppData\Local\Programs\PHP\8.2\php.exe e:\object\ChengXing\ChengXing-PHP\tests\load_test.php list_query
C:\Users\ASUS\AppData\Local\Programs\PHP\8.2\php.exe e:\object\ChengXing\ChengXing-PHP\tests\load_test.php batch_create
C:\Users\ASUS\AppData\Local\Programs\PHP\8.2\php.exe e:\object\ChengXing\ChengXing-PHP\tests\load_test.php concurrent_pay
```
