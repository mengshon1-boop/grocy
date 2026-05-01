-- 测试脚本：验证 chores 的日期计算逻辑
-- 这个脚本测试每日、每周、每月周期的 next_estimated_execution_time 计算
-- 以及跨月底日期和重复提交的问题

-- ============================================
-- 测试1: 每日周期的日期计算
-- ============================================
.print '=== 测试1: 每日周期 ==='

-- 模拟：上次执行时间是 2024-01-15 08:00:00，周期1天，start_date 是 2024-01-01 09:00:00
-- 预期：下次应该是 2024-01-16 09:00:00（保持 start_date 的时间）

SELECT 
    '2024-01-15 08:00:00' as last_tracked_time,
    '2024-01-01 09:00:00' as start_date,
    DATETIME(
        SUBSTR(CAST(DATETIME('2024-01-15 08:00:00', '+1 days') AS TEXT), 1, 11) || 
        SUBSTR(CAST('2024-01-01 09:00:00' AS TEXT), -8)
    ) as next_estimated_execution_time;

-- 测试边界：跨月底
.print '\n--- 每日周期跨月底测试 ---'
SELECT 
    '2024-01-31 08:00:00' as last_tracked_time,
    '2024-01-01 09:00:00' as start_date,
    DATETIME(
        SUBSTR(CAST(DATETIME('2024-01-31 08:00:00', '+1 days') AS TEXT), 1, 11) || 
        SUBSTR(CAST('2024-01-01 09:00:00' AS TEXT), -8)
    ) as next_estimated_execution_time,
    '预期: 2024-02-01 09:00:00' as expected;

-- ============================================
-- 测试2: 每月周期的日期计算（关键问题！）
-- ============================================
.print '\n=== 测试2: 每月周期 ==='

-- 当前逻辑：DATETIME(MAX(l.tracked_time), 'start of month', '+' || period_interval || ' month', '+' || (period_days - 1) || ' day')

-- 场景A：正常日期（1月15日执行，每月15日）
.print '\n--- 场景A：正常日期 ---'
SELECT 
    '2024-01-15 08:00:00' as last_tracked_time,
    1 as period_interval,
    15 as period_days,
    DATETIME('2024-01-15 08:00:00', 'start of month', '+1 month', '+14 days') as next_estimated_execution_time,
    '预期: 2024-02-15' as expected;

-- 场景B：月底日期 - 关键问题！
-- 1月31日执行，period_days=31（每月最后一天）
-- 问题：当前逻辑会先取月初，再加月份，再加日期
.print '\n--- 场景B：月底日期（问题所在）---'
SELECT 
    '2024-01-31 08:00:00' as last_tracked_time,
    1 as period_interval,
    31 as period_days,
    DATETIME('2024-01-31 08:00:00', 'start of month', '+1 month', '+30 days') as next_estimated_execution_time,
    '问题：实际得到 2024-03-02（因为2024年2月只有29天）' as actual_result,
    '预期应该是: 2024-02-29（2月最后一天）' as expected_behavior;

-- 验证计算过程
.print '\n--- 验证计算过程 ---'
SELECT 
    DATETIME('2024-01-31', 'start of month') as step1_start_of_month,  -- 2024-01-01
    DATETIME('2024-01-31', 'start of month', '+1 month') as step2_add_month,  -- 2024-02-01
    DATETIME('2024-01-31', 'start of month', '+1 month', '+30 days') as step3_add_days;  -- 2024-03-02

-- 场景C：更好的计算方式（建议修复）
.print '\n--- 建议的修复方案 ---'
.print '方案：使用 "last day of month" 修饰符来处理月底日期'

-- 更好的方式：对于 period_days > 目标月的天数，应该取该月最后一天
SELECT 
    '2024-01-31' as last_tracked_time,
    DATETIME('2024-01-31', '+1 month', 'start of month', '+30 days') as current_logic,  -- 有问题
    DATETIME('2024-01-31', '+1 month', 'start of month', '+1 month', '-1 day') as last_day_feb,  -- 2024-02-29
    '或者使用: DATETIME(..., "+1 month", "weekday 0", ...) 等更复杂的逻辑' as note;

-- ============================================
-- 测试3: 重复提交问题分析
-- ============================================
.print '\n=== 测试3: 重复提交问题 ==='
.print '问题：TrackChore 方法没有检查是否已经存在针对同一 scheduled_execution_time 的记录'

-- 创建模拟表来演示问题
CREATE TABLE IF NOT EXISTS test_chores_log (
    id INTEGER PRIMARY KEY,
    chore_id INTEGER,
    tracked_time DATETIME,
    scheduled_execution_time DATETIME,
    undone INTEGER DEFAULT 0
);

-- 第一次执行
INSERT INTO test_chores_log (chore_id, tracked_time, scheduled_execution_time)
VALUES (1, '2024-01-15 08:00:00', '2024-01-15 09:00:00');

-- 第二次（重复）执行 - 同样的 scheduled_execution_time
-- 当前代码会允许插入！
INSERT INTO test_chores_log (chore_id, tracked_time, scheduled_execution_time)
VALUES (1, '2024-01-15 08:00:01', '2024-01-15 09:00:00');

.print '当前状态：'
SELECT * FROM test_chores_log;

.print '\n问题：有2条记录针对同一个 scheduled_execution_time！'
.print '后果：next_estimated_execution_time 会基于最新的 tracked_time 再往后推'

-- 演示：如果基于 MAX(tracked_time) 计算
.print '\n演示日期计算的影响：'
SELECT 
    MAX(tracked_time) as latest_tracked_time,
    '如果这是一个每日任务...' as note,
    DATETIME(MAX(tracked_time), '+1 days') as next_based_on_latest,
    '但实际应该只推1天，而不是基于重复提交的时间' as issue;

-- ============================================
-- 测试4: 每周周期的计算
-- ============================================
.print '\n=== 测试4: 每周周期 ==='

-- 当前逻辑使用子查询：(SELECT tracked_time FROM chores_log WHERE chore_id = h.id ORDER BY tracked_time DESC LIMIT 1)
-- 而外层使用 MAX(l.tracked_time)

.print '验证 MAX() 与 ORDER BY DESC LIMIT 1 是否等价：'
SELECT 
    (SELECT tracked_time FROM test_chores_log WHERE chore_id = 1 ORDER BY tracked_time DESC LIMIT 1) as subquery_result,
    MAX(tracked_time) as max_result,
    CASE 
        WHEN (SELECT tracked_time FROM test_chores_log WHERE chore_id = 1 ORDER BY tracked_time DESC LIMIT 1) = MAX(tracked_time) 
        THEN '等价' 
        ELSE '不等价（潜在问题）' 
    END as comparison
FROM test_chores_log
WHERE chore_id = 1;

-- 清理
DROP TABLE IF EXISTS test_chores_log;

.print '\n=== 测试完成 ==='
