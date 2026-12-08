<?php

// 调试模式（为 true 时会打印每个数据块的哈希明细）
define('DEBUG_MODEL', true);

// Master 数据库连接信息
define('MASTER_HOST', '127.0.0.1');
define('MASTER_PORT', '3306');
define('MASTER_USER', 'root');
define('MASTER_PASS', '123456');
define('MASTER_NAME', 'check0');

// Slave 数据库连接信息
define('SLAVE_HOST', '127.0.0.1');
define('SLAVE_PORT', '3306');
define('SLAVE_USER', 'root');
define('SLAVE_PASS', '123456');
define('SLAVE_NAME', 'check1');

// Redis 连接信息
define('REDIS_HOST', '127.0.0.1');
define('REDIS_PORT', '6379');
define('REDIS_PASS', '123456');
define('REDIS_DB', 1);

// 数据表分块大小
define('MC_STEP', 30 * 100);

// 定时计算哈希值时间周期（单位s）
define('MC_TIMER', 1);

// 数据库哈希计算任务结束标识
define('MC_COMPLETE', 'mc_complate');

// 数据库哈希计算任务失败标识
define('MC_FAILED', 'mc_failed');

// 最大主键 ID （0 为不限制，自动取表的最大主键）
define('MC_MAX_ID', 0);

// 最小主键 ID
define('MC_MIN_ID', 0);

// 检查的同步表名称
define('MC_TABLE_NAME', 'tb_ma_log');

// 主键字段名（留空自动读取表的主键，仅支持单列数值主键）
define('MC_PRIMARY_KEY', '');

// 不参与校验的字段，多个用英文逗号分隔（例如自增的 updated_at）
define('MC_IGNORE_COLUMNS', '');

// group_concat_max_len 的最小值（0 为按分块大小自动计算）
define('GROPUP_CONCAT_MAX', 0);
