# my-checksum

多数据库（主/从）表数据一致性校验工具，基于 [Workerman](https://github.com/walkor/workerman) 常驻进程 +
Redis 集合做分块哈希比对。

## 环境要求

- PHP >= 8.1（已在 **PHP 8.4** 下验证，无任何 Deprecated / Warning 输出）
- 扩展：`pdo_mysql`、`posix`、`pcntl`
- Redis（用于暂存分块哈希结果）
- MySQL / MariaDB（主库、从库可分别配置连接信息）

## 安装

```bash
composer install   # 或 composer update
```

依赖版本（见 `composer.json`）：

| 包 | 版本 | 说明 |
| --- | --- | --- |
| workerman/workerman | ^5.2 | 兼容 PHP 8.4，替换了 4.x 中已废弃的 `E_STRICT` 与动态属性用法 |
| workerman/mysql | ^1.0.9 | 使用 PDO 实现 |
| workerman/redis | ^2.1 | 异步 Redis 客户端 |

## 配置

```bash
cp config-default.php config.php
```

然后按实际环境修改 `config.php`：

| 配置项 | 说明 |
| --- | --- |
| `DEBUG_MODEL` | 是否打印每个数据块的哈希明细 |
| `MASTER_*` / `SLAVE_*` | 主库 / 从库连接信息与库名 |
| `REDIS_*` | Redis 连接信息（密码为空时不发送 `AUTH`） |
| `MC_STEP` | 单个数据块的行数（默认 3000） |
| `MC_TIMER` | 每 N 秒计算一个数据块 |
| `MC_TABLE_NAME` | 需要校验的表名 |
| `MC_MIN_ID` / `MC_MAX_ID` | 校验的主键区间，`MC_MAX_ID = 0` 表示自动取表的最大主键 |
| `MC_PRIMARY_KEY` | 主键字段名，留空自动读取表主键（仅支持单列数值主键） |
| `MC_IGNORE_COLUMNS` | 不参与校验的字段，逗号分隔（如自增的 `updated_at`） |
| `GROPUP_CONCAT_MAX` | `group_concat_max_len` 的最小值，0 表示按分块大小自动计算 |

> 不再需要手写 `sql/<库名>/<表名>.sql` 模板：校验 SQL 会按表结构自动生成。

## 运行

```bash
php main.php start        # 前台运行，校验完成后自动退出
php main.php start -d     # 后台运行
php main.php stop         # 停止
php main.php status       # 查看状态
```

进程划分（`count = 3`）：

- `0` 号进程：汇总核对进程，等待两个计算进程完成后比对 Redis 中的分块哈希
- `1` 号进程：Master 数据块哈希计算
- `2` 号进程：Slave 数据块哈希计算

输出示例：

```
Master: 开始计算数据块哈希值（表 tb_ma_log，主键 id，ID 范围 0 - 2500，字段 id,user_name,...）
Slave : ...
Notice: 正在检查数据一致性
Success: 所有数据核对完成，全部一致！
```

不一致时会分别列出「仅在 Master 中存在」和「仅在 Slave 中存在」的数据块（格式：
`表名-起始ID-结束ID-行数-哈希值`）。

## 校验原理

1. 按主键区间 `[start, start + MC_STEP)` 分块扫描；
2. 每行把**所有字段**按 `'v' + 字节长度 + ':' + 值`（NULL 记为 `'N'`）编码后拼接，取 `MD5` 作为行哈希；
3. 块内行哈希按主键排序、无分隔符 `GROUP_CONCAT` 后再取 `MD5` 作为块哈希；
4. 两端块哈希写入 Redis 集合，最后做双向集合差异比对。

## 本次修复的问题

### 1. 支持 PHP 8.4

- 依赖升级到 Workerman 5.x / workerman/mysql 1.0.9 / workerman/redis 2.1，消除了 4.x 在 PHP 8.4
  下的 `E_STRICT`、动态属性（`Worker::$workerId`、`Worker::$socket`、`Worker::$status`）等废弃告警；
- 自建进程间不再通过 `$worker->MasterDb` 这类动态属性传连接，改为普通对象字段；
- 全部文件启用 `declare(strict_types=1)`。

### 2. 字段为 NULL 时校验结果错误（核心修复）

原写法类似：

```sql
MD5(CONCAT(id, user_name, amount, ...))
```

`CONCAT` 只要遇到一个 `NULL` 就整体返回 `NULL`，于是 `MD5(NULL) = NULL`，
`GROUP_CONCAT` 会**静默跳过整行**。后果是：

- 一行中只要有一个字段为 `NULL`，该行的任何修改都校验不出来（漏报）；
- 只有一侧出现 `NULL` 时报错位置也难以定位（误报）；
- `COUNT(*)` 仍然统计到这些行，行数对得上，更难发现。

现在每列都显式编码：

```sql
IFNULL(CONCAT('v', LENGTH(`col`), ':', `col`), 'N')
```

- `NULL` → `'N'`
- 非 NULL → `'v' + 字节长度 + ':' + 值`

长度前缀保证编码无歧义，`NULL`、空字符串、字符串 `"N"` 等取值都能区分开，行数也恒等于 `COUNT(*)`。

验证示例（一行其它字段被篡改、且该行仍含 NULL）：

```
旧写法： master hash = 10141fc4...  slave hash = 10141fc4...  => 判定一致（漏报）
新写法： master hash = d89d2377...  slave hash = dd0b265e...  => 判定不一致
```

### 3. `group_concat_max_len` 截断导致漏报

`GROUP_CONCAT` 默认只保留 1024 字节，一个数据块里超过约 32 行就会被静默截断，
超出部分的数据差异完全不可见。现在每个会话都按分块大小自动设置：

```
SET SESSION group_concat_max_len = max(MC_STEP * 32 + 1024, GROPUP_CONCAT_MAX)
```

验证：单块 1500 行、只在最后一行篡改时，未设置该变量两端哈希相同（漏报），设置后不同（检出）。

### 4. 差异比对只比了一个方向

原实现只用 `sDiff(master, slave)`，只能发现「主库有、从库没有」的块，
**从库多出来的数据永远检测不到**。现在改为双向比对并分别输出。

### 5. 分块/主键相关的问题

- 主键不连续（中间有大段空洞）时，空块不再被当作「已到达末尾」而提前结束；
- `MC_MAX_ID` 现在是真正的上界，最后一个数据块会截断到 `MC_MAX_ID + 1`，不会再扫到范围外的数据；
- 自动读取表结构：没有主键、联合主键、主键非数值类型时给出明确报错，而不是算出错误结果。

### 6. 异常不再静默

任一计算进程出错（连接失败、表结构不合法、SQL 报错等）都会写入失败标识 `mc_failed`，
汇总进程立即终止并输出错误，不会把「没算完」当成「全部一致」。

## 已知限制

- 只支持**单列数值主键**（`tinyint` ~ `bigint`、`decimal` 等），联合主键请改造表或扩展代码；
- 校验的是某一时刻的快照，运行期间的数据写入可能造成边界块不一致；
- 主键区间之外的更新不会被检查（可用 `MC_MIN_ID` / `MC_MAX_ID` 控制范围）。
