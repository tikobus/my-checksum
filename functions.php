<?php

declare(strict_types=1);

use Workerman\MySQL\Connection;
use Workerman\Redis\Client;
use Workerman\Worker;

/**
 * 表结构信息（主键 + 参与校验的字段）
 */
final class McTableSchema
{
    /**
     * @param list<string> $columns
     */
    public function __construct(
        public readonly string $table,
        public readonly string $primaryKey,
        public readonly array $columns,
    ) {
    }
}

/**
 * 创建 Redis 异步客户端
 */
function NewRedisClient(): Client
{
    $client = new Client(sprintf('redis://%s:%s', REDIS_HOST, REDIS_PORT));
    if (!empty(REDIS_PASS)) {
        $client->auth(REDIS_PASS);
    }
    $client->select(REDIS_DB);
    return $client;
}

/**
 * Master 数据块哈希集合 key
 */
function MasterChecksumKey(): string
{
    return 'master_checksum_' . MC_TABLE_NAME;
}

/**
 * Slave 数据块哈希集合 key
 */
function SlaveChecksumKey(): string
{
    return 'slave_checksum_' . MC_TABLE_NAME;
}

/**
 * 清理本次任务的 Redis 数据
 */
function ClearTask(Client $client): void
{
    $client->del('MasterDbChecked');
    $client->del('SlaveDbChecked');
    $client->del(MasterChecksumKey());
    $client->del(SlaveChecksumKey());
}

/**
 * 转义标识符（表名 / 字段名）
 */
function QuoteIdentifier(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

/**
 * 读取表结构：主键字段、参与校验的字段列表
 *
 * @throws RuntimeException 表不存在、没有主键、联合主键、主键非数值类型
 */
function LoadTableSchema(Connection $db, string $table, string $primaryKey = '', string $ignoreColumns = ''): McTableSchema
{
    $columns = [];
    $columnTypes = [];
    foreach ($db->query(sprintf('SHOW COLUMNS FROM %s', QuoteIdentifier($table))) as $row) {
        $columns[] = (string) $row['Field'];
        $columnTypes[(string) $row['Field']] = strtolower((string) $row['Type']);
    }

    if ($columns === []) {
        throw new RuntimeException(sprintf('数据表 %s 不存在或没有任何字段', $table));
    }

    if ($primaryKey === '') {
        $primaryKeys = [];
        $keys = $db->query(sprintf("SHOW KEYS FROM %s WHERE Key_name = 'PRIMARY'", QuoteIdentifier($table)));
        foreach ($keys as $key) {
            $primaryKeys[(int) $key['Seq_in_index']] = (string) $key['Column_name'];
        }
        ksort($primaryKeys);

        if ($primaryKeys === []) {
            throw new RuntimeException(sprintf(
                '数据表 %s 没有主键，无法分块校验，请在配置中通过 MC_PRIMARY_KEY 指定主键字段',
                $table
            ));
        }
        if (count($primaryKeys) > 1) {
            throw new RuntimeException(sprintf(
                '数据表 %s 使用了联合主键（%s），暂不支持，请通过 MC_PRIMARY_KEY 指定单列数值主键',
                $table,
                implode(', ', $primaryKeys)
            ));
        }
        $primaryKey = (string) reset($primaryKeys);
    }

    if (!isset($columnTypes[$primaryKey])) {
        throw new RuntimeException(sprintf('数据表 %s 中不存在主键字段 %s', $table, $primaryKey));
    }

    // 分块依赖主键做数值运算，必须是数值型字段
    if (!preg_match('/^(tinyint|smallint|mediumint|int|integer|bigint|decimal|numeric)\b/', $columnTypes[$primaryKey])) {
        throw new RuntimeException(sprintf(
            '数据表 %s 的主键字段 %s 不是数值类型（%s），无法按 ID 分块校验',
            $table,
            $primaryKey,
            $columnTypes[$primaryKey]
        ));
    }

    $ignore = [];
    foreach (explode(',', $ignoreColumns) as $name) {
        $name = trim($name);
        if ($name !== '') {
            $ignore[$name] = true;
        }
    }

    $checkedColumns = [];
    foreach ($columns as $column) {
        if (!isset($ignore[$column])) {
            $checkedColumns[] = $column;
        }
    }

    if ($checkedColumns === []) {
        throw new RuntimeException(sprintf('数据表 %s 没有需要校验的字段', $table));
    }

    return new McTableSchema($table, $primaryKey, $checkedColumns);
}

/**
 * 读取主键最大值，空表返回 null
 */
function GetMaxPrimaryKey(Connection $db, McTableSchema $schema): ?int
{
    $rows = $db->query(sprintf(
        'SELECT MAX(%s) AS `max_id` FROM %s',
        QuoteIdentifier($schema->primaryKey),
        QuoteIdentifier($schema->table)
    ));

    $maxId = $rows[0]['max_id'] ?? null;
    if ($maxId === null) {
        return null;
    }

    return (int) $maxId;
}

/**
 * 生成数据块哈希 SQL
 *
 * 与最初的 CONCAT 写法相比，这里对 NULL 做了显式的编码处理：
 *   - NULL                => 'N'
 *   - 非 NULL 的值        => 'v' + 字节长度 + ':' + 值
 * 因此 NULL、空字符串、字符串 "N" 等任意取值都会被区分开，
 * 且每行的编码是无歧义的（长度前缀），不会因为 NULL 被 CONCAT 吞掉而漏掉整行。
 *
 * 行哈希固定为 32 位 MD5，再用 GROUP_CONCAT（按主键排序、无分隔符）拼接后整体 MD5，
 * 保证同一批数据在 Master / Slave 两端得到完全一致的结果。
 */
function BuildChecksumSql(McTableSchema $schema, int $start, int $end): string
{
    $valueExpressions = [];
    foreach ($schema->columns as $column) {
        $quoted = QuoteIdentifier($column);
        // CONCAT 遇到 NULL 会返回 NULL，IFNULL 把它变成 'N'，不会丢行
        $valueExpressions[] = sprintf("IFNULL(CONCAT('v', LENGTH(%s), ':', %s), 'N')", $quoted, $quoted);
    }

    $table = QuoteIdentifier($schema->table);
    $primaryKey = QuoteIdentifier($schema->primaryKey);
    $tableName = str_replace("'", "''", $schema->table);

    return sprintf(
        "SELECT '%s' AS `table`, %d AS `start`, %d AS `end`, COUNT(*) AS `lines`,"
        . " MD5(GROUP_CONCAT(`__mc_row_hash` ORDER BY `__mc_pk` SEPARATOR '')) AS `hash_md5`"
        . ' FROM (SELECT %s AS `__mc_pk`, MD5(CONCAT(%s)) AS `__mc_row_hash` FROM %s WHERE %s >= %d AND %s < %d) AS `__mc_block`',
        $tableName,
        $start,
        $end,
        $primaryKey,
        implode(', ', $valueExpressions),
        $table,
        $primaryKey,
        $start,
        $primaryKey,
        $end,
    );
}

/**
 * 数据块哈希结果序列化（写入 Redis 的 set 成员）
 */
function GetQueryContent(array $query, string $model = ''): string
{
    if ($model === '') {
        return sprintf(
            '%s-%s-%s-%s-%s',
            $query['table'],
            $query['start'],
            $query['end'],
            $query['lines'],
            $query['hash_md5']
        );
    }

    return sprintf(
        '{"table_name":"%s", "start_line":"%s", "end_line":"%s", "result_lines":"%s", "hash_md5":"%s"}',
        $query['table'],
        $query['start'],
        $query['end'],
        $query['lines'],
        $query['hash_md5']
    );
}

function GetColorText(string $color, string $text): string
{
    switch ($color) {
        case 'RED':
            $out = '[41m';
            break;
        case 'GREEN':
            $out = '[42m';
            break;
        case 'YELLOW':
            $out = '[43m';
            break;
        case 'BLUE':
            $out = '[44m';
            break;
        case 'MAGENTA':
            $out = '[45m';
            break;
        case 'CYAN':
            $out = '[46m';
            break;
        case 'WHITE':
            $out = '[47m';
            break;
        default:
            $out = '[40m';
            break;
    }
    return chr(27) . $out . $text . chr(27) . '[0m';
}

function MC_Log(string $model, string $message): void
{
    switch (strtolower($model)) {
        case 'master':
            $color = 'BLUE';
            $name = 'Master';
            break;
        case 'slave':
            $color = 'CYAN';
            $name = 'Slave';
            break;
        case 'success':
            $color = 'GREEN';
            $name = 'Success';
            break;
        case 'error':
            $color = 'RED';
            $name = 'Error';
            break;
        case 'notice':
            $color = 'MAGENTA';
            $name = 'Notice';
            break;
        default:
            $color = 'WHITE';
            $name = 'Default';
            break;
    }

    // 多个子进程同时输出，一次性写出整行，避免日志被其他进程的输出打断
    echo GetColorText($color, $name) . ': ' . $message . PHP_EOL;
}

/**
 * 关闭主进程（停止全部 Worker）
 */
function CloseMasterWorker(): void
{
    if (!file_exists(Worker::$pidFile)) {
        return;
    }
    $pid = (int) file_get_contents(Worker::$pidFile);
    if ($pid > 0) {
        \posix_kill($pid, \SIGINT);
    }
}
