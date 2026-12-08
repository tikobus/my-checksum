<?php

declare(strict_types=1);

use Workerman\Timer;
use Workerman\Worker;

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/config.php';
require __DIR__ . '/functions.php';
require __DIR__ . '/checksum.php';

$worker = new Worker();

/**
 * 设置进程数：
 *   0 => 汇总核对进程
 *   1 => Master 数据块哈希计算进程
 *   2 => Slave 数据块哈希计算进程
 */
$worker->count = 3;

/**
 * 设置任务名
 */
$worker->name = 'MC_Worker';

/**
 * 子进程业务逻辑
 */
$worker->onWorkerStart = function (Worker $worker): void {
    switch ($worker->id) {
        case 0:
            RunChecker();
            break;
        case 1:
            (new McChecksumWorker(
                'Master',
                MASTER_HOST,
                (int) MASTER_PORT,
                MASTER_USER,
                MASTER_PASS,
                MASTER_NAME,
                MasterChecksumKey(),
                'MasterDbChecked'
            ))->start();
            break;
        case 2:
            (new McChecksumWorker(
                'Slave',
                SLAVE_HOST,
                (int) SLAVE_PORT,
                SLAVE_USER,
                SLAVE_PASS,
                SLAVE_NAME,
                SlaveChecksumKey(),
                'SlaveDbChecked'
            ))->start();
            break;
        default:
            break;
    }
};

/**
 * 汇总核对进程
 *
 * 等待 Master / Slave 两个进程把数据块哈希全部写入 Redis 后，
 * 对比两个集合的差异并输出结果。
 */
function RunChecker(): void
{
    $cache = NewRedisClient();

    // 清理上一次运行残留的状态
    ClearTask($cache);

    $timerId = 0;
    $finished = false;

    $timerId = Timer::add(MC_TIMER, function () use ($cache, &$timerId, &$finished): void {
        if ($finished) {
            return;
        }

        $cache->mGet(['MasterDbChecked', 'SlaveDbChecked'], function ($result) use ($cache, &$timerId, &$finished): void {
            if ($finished) {
                return;
            }

            $masterDone = $result[0] ?? null;
            $slaveDone = $result[1] ?? null;

            if ($masterDone === MC_FAILED || $slaveDone === MC_FAILED) {
                $finished = true;
                MC_Log('Error', '数据块哈希值计算失败，本次核对终止');
                ClearTask($cache);
                StopChecker($timerId);
                return;
            }

            if ($masterDone !== MC_COMPLETE || $slaveDone !== MC_COMPLETE) {
                return;
            }

            $finished = true;
            MC_Log('Notice', '正在检查数据一致性');

            $cache->sMembers(MasterChecksumKey(), function ($master) use ($cache, &$timerId): void {
                $master = is_array($master) ? $master : [];

                $cache->sMembers(SlaveChecksumKey(), function ($slave) use ($cache, $master, &$timerId): void {
                    $slave = is_array($slave) ? $slave : [];

                    $onlyMaster = array_values(array_diff($master, $slave));
                    $onlySlave = array_values(array_diff($slave, $master));
                    sort($onlyMaster);
                    sort($onlySlave);

                    if ($onlyMaster === [] && $onlySlave === []) {
                        MC_Log('Success', '所有数据核对完成，全部一致！');
                    } else {
                        $messages = ['核对不一致的数据分布：'];
                        if ($onlyMaster !== []) {
                            $messages[] = '仅在 Master 中存在（共 ' . count($onlyMaster) . ' 块）：';
                            $messages[] = implode("\n", $onlyMaster);
                        }
                        if ($onlySlave !== []) {
                            $messages[] = '仅在 Slave 中存在（共 ' . count($onlySlave) . ' 块）：';
                            $messages[] = implode("\n", $onlySlave);
                        }
                        MC_Log('Error', implode("\n", $messages));
                    }

                    // 清理 Redis 信息并结束任务
                    ClearTask($cache);
                    StopChecker($timerId);
                });
            });
        });
    });
}

/**
 * 停止汇总核对定时器并关闭主进程
 */
function StopChecker(int $timerId): void
{
    if ($timerId > 0) {
        Timer::del($timerId);
    }
    CloseMasterWorker();
}

Worker::runAll();
