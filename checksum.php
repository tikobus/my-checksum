<?php

declare(strict_types=1);

use Workerman\MySQL\Connection;
use Workerman\Redis\Client;
use Workerman\Timer;

/**
 * 数据块哈希计算进程（Master / Slave 通用）
 *
 * 每 MC_TIMER 秒处理一个数据块，把数据块的哈希结果写入 Redis 集合，
 * 全部处理完成后写入完成标识，由 0 号进程统一做差异比对。
 */
final class McChecksumWorker
{
    /** 单个数据块行哈希的长度（MD5） */
    private const ROW_HASH_LENGTH = 32;

    private ?Connection $db = null;
    private ?Client $cache = null;
    private ?McTableSchema $schema = null;
    private ?int $maxId = null;
    private int $current;
    private bool $prepared = false;
    private ?int $timerId = null;

    public function __construct(
        private readonly string $role,
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        private readonly string $password,
        private readonly string $database,
        private readonly string $checksumKey,
        private readonly string $doneKey,
    ) {
        $this->current = (int) MC_MIN_ID;
    }

    public function start(): void
    {
        $this->timerId = Timer::add(MC_TIMER, function (): void {
            $this->tick();
        });
    }

    private function tick(): void
    {
        try {
            $this->prepare();

            if ($this->isFinished()) {
                $this->finish();
                return;
            }

            $block = $this->calculateBlock();
            if ($block !== null) {
                $this->cache->sAdd($this->checksumKey, $block);
            }

            if ($this->isFinished()) {
                $this->finish();
            }
        } catch (\Throwable $e) {
            // 不能让异常静默退出：标记失败，避免把不完整的结果当成"全部一致"
            MC_Log('Error', sprintf('%s 进程校验失败: %s', $this->role, $e->getMessage()));
            $this->finish(MC_FAILED);
        }
    }

    private function prepare(): void
    {
        if ($this->prepared) {
            return;
        }

        $this->cache = NewRedisClient();
        // 清理上一次运行残留的数据
        $this->cache->del($this->checksumKey);
        $this->cache->del($this->doneKey);

        $this->db = new Connection(
            $this->host,
            (string) $this->port,
            $this->user,
            $this->password,
            $this->database
        );

        // group_concat_max_len 必须能容纳一个数据块内所有行的哈希，
        // 否则 MySQL 会静默截断，导致本该不一致的块算出相同的哈希。
        $this->db->query(sprintf(
            'SET SESSION group_concat_max_len = %d',
            max((int) MC_STEP * self::ROW_HASH_LENGTH + 1024, (int) GROPUP_CONCAT_MAX)
        ));

        $this->schema = LoadTableSchema($this->db, MC_TABLE_NAME, MC_PRIMARY_KEY, MC_IGNORE_COLUMNS);
        $this->maxId = MC_MAX_ID > 0 ? MC_MAX_ID : GetMaxPrimaryKey($this->db, $this->schema);
        $this->prepared = true;

        MC_Log($this->role, sprintf(
            '%s: 开始计算数据块哈希值（表 %s，主键 %s，ID 范围 %d - %s，字段 %s）',
            $this->role,
            $this->schema->table,
            $this->schema->primaryKey,
            $this->current,
            $this->maxId === null ? '空表' : (string) $this->maxId,
            implode(',', $this->schema->columns)
        ));
    }

    /**
     * 是否已经没有任何数据块需要处理
     */
    private function isFinished(): bool
    {
        return $this->maxId === null || $this->current > $this->maxId;
    }

    /**
     * 计算一个数据块的哈希，空块返回 null
     *
     * @throws RuntimeException
     */
    private function calculateBlock(): ?string
    {
        $start = $this->current;
        // 最后一个数据块截断到最大 ID，保证 MC_MAX_ID 是真正的上界
        $end = $this->maxId === null ? $start : min($start + MC_STEP, $this->maxId + 1);

        $rows = $this->db->query(BuildChecksumSql($this->schema, $start, $end));
        $block = is_array($rows) ? ($rows[0] ?? null) : null;

        if (!is_array($block) || !array_key_exists('lines', $block)) {
            throw new RuntimeException('校验 SQL 没有返回预期的结果，请检查数据库连接与表结构');
        }

        $this->current = $end;

        if (DEBUG_MODEL) {
            MC_Log($this->role, GetQueryContent($block, 'DEBUG'));
        }

        // 空块（主键不连续时会出现）不写入结果，但不能据此判定任务结束
        if ((int) $block['lines'] < 1) {
            return null;
        }

        return GetQueryContent($block);
    }

    private function finish(string $state = MC_COMPLETE): void
    {
        if ($this->timerId !== null) {
            Timer::del($this->timerId);
            $this->timerId = null;
        }

        if ($this->cache === null) {
            $this->cache = NewRedisClient();
        }
        $this->cache->set($this->doneKey, $state);

        MC_Log($this->role, sprintf('%s: %s', $this->role, $state === MC_COMPLETE ? '数据块哈希值计算完成' : '数据块哈希值计算失败'));
    }
}
