<?php

error_reporting(E_ALL);
ini_set('display_errors', 1);

define('GROCY_DATAPATH', __DIR__ . '/data');
define('GROCY_MODE', 'dev');
define('GROCY_DEFAULT_LOCALE', 'en');
define('GROCY_USER_ID', 1);

if (!file_exists(GROCY_DATAPATH)) {
    mkdir(GROCY_DATAPATH, 0755, true);
}

if (!file_exists(GROCY_DATAPATH . '/config.php')) {
    copy(__DIR__ . '/config-dist.php', GROCY_DATAPATH . '/config.php');
}

require_once __DIR__ . '/packages/autoload.php';
require_once GROCY_DATAPATH . '/config.php';
require_once __DIR__ . '/config-dist.php';
require_once __DIR__ . '/helpers/extensions.php';

use Grocy\Services\DatabaseService;
use Grocy\Services\ChoresService;
use Grocy\Services\DatabaseMigrationService;

class ChoresTest
{
    private $db;
    private $choresService;
    private $testDbPath;
    private $failed = 0;
    private $passed = 0;

    public function __construct()
    {
        $this->testDbPath = GROCY_DATAPATH . '/test_chores.db';
        
        if (file_exists($this->testDbPath)) {
            unlink($this->testDbPath);
        }
        
        $this->initFreshDatabase();
        
        $this->db = DatabaseService::GetInstance()->GetDbConnectionRaw();
        $this->choresService = ChoresService::GetInstance();
    }

    private function initFreshDatabase()
    {
        $originalDbPath = GROCY_DATAPATH . '/grocy.db';
        $testDbPath = $this->testDbPath;
        
        $pdo = new PDO('sqlite:' . $testDbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        
        $migrationsDir = __DIR__ . '/migrations';
        $migrationFiles = glob($migrationsDir . '/*.sql');
        natsort($migrationFiles);
        
        foreach ($migrationFiles as $file) {
            $sql = file_get_contents($file);
            $statements = $this->splitSqlStatements($sql);
            foreach ($statements as $stmt) {
                if (trim($stmt) !== '') {
                    try {
                        $pdo->exec($stmt);
                    } catch (Exception $e) {
                    }
                }
            }
        }
        
        $phpMigrationFiles = glob($migrationsDir . '/*.php');
        natsort($phpMigrationFiles);
        
        foreach ($phpMigrationFiles as $file) {
            if (basename($file) !== '8888.php') {
                try {
                    include $file;
                } catch (Exception $e) {
                }
            }
        }
        
        $this->seedTestData($pdo);
        
        $pdo = null;
        
        $GLOBALS['GROCY_TEST_DB_PATH'] = $testDbPath;
    }

    private function splitSqlStatements($sql)
    {
        $statements = [];
        $current = '';
        $inString = false;
        $stringChar = '';
        
        for ($i = 0; $i < strlen($sql); $i++) {
            $char = $sql[$i];
            
            if (!$inString && ($char === "'" || $char === '"')) {
                $inString = true;
                $stringChar = $char;
                $current .= $char;
            } elseif ($inString && $char === $stringChar) {
                $inString = false;
                $current .= $char;
            } elseif (!$inString && $char === ';') {
                $statements[] = $current;
                $current = '';
            } else {
                $current .= $char;
            }
        }
        
        if (trim($current) !== '') {
            $statements[] = $current;
        }
        
        return $statements;
    }

    private function seedTestData($pdo)
    {
        $pdo->exec("INSERT INTO users (id, username, display_name, password) VALUES (1, 'admin', 'Admin', 'test')");
        
        $pdo->exec("
            INSERT INTO chores (id, name, period_type, period_interval, period_days, start_date, active, track_date_only, rollover, assignment_type)
            VALUES (1, 'Daily Chore', 'daily', 1, NULL, '2024-01-01 09:00:00', 1, 1, 1, 'no-assignment')
        ");
        
        $pdo->exec("
            INSERT INTO chores (id, name, period_type, period_interval, period_days, start_date, active, track_date_only, rollover, assignment_type, period_config)
            VALUES (2, 'Weekly Chore', 'weekly', 1, NULL, '2024-01-01 09:00:00', 1, 1, 1, 'no-assignment', 'monday')
        ");
        
        $pdo->exec("
            INSERT INTO chores (id, name, period_type, period_interval, period_days, start_date, active, track_date_only, rollover, assignment_type)
            VALUES (3, 'Monthly Chore (15th)', 'monthly', 1, 15, '2024-01-01 09:00:00', 1, 1, 1, 'no-assignment')
        ");
        
        $pdo->exec("
            INSERT INTO chores (id, name, period_type, period_interval, period_days, start_date, active, track_date_only, rollover, assignment_type)
            VALUES (4, 'Monthly Chore (31st)', 'monthly', 1, 31, '2024-01-01 09:00:00', 1, 1, 1, 'no-assignment')
        ");
    }

    private function assertEqual($expected, $actual, $message = '')
    {
        if ($expected === $actual) {
            $this->passed++;
            echo "✓ PASS: $message\n";
            echo "  Expected: $expected\n";
            echo "  Actual:   $actual\n\n";
            return true;
        } else {
            $this->failed++;
            echo "✗ FAIL: $message\n";
            echo "  Expected: $expected\n";
            echo "  Actual:   $actual\n\n";
            return false;
        }
    }

    public function test1_DailyChoreExecution()
    {
        echo "=== Test 1: Daily Chore Execution ===\n\n";
        
        $stmt = $this->db->prepare("SELECT next_estimated_execution_time FROM chores_current WHERE chore_id = 1");
        $stmt->execute();
        $nextTime = $stmt->fetchColumn();
        
        $logId1 = $this->choresService->TrackChore(1, '2024-01-15 08:00:00', 1, false);
        
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM chores_log WHERE chore_id = 1 AND undone = 0");
        $stmt->execute();
        $count1 = $stmt->fetchColumn();
        
        $this->assertEqual(1, $count1, "After first execution, chores_log should have 1 record");
        
        $logId2 = $this->choresService->TrackChore(1, '2024-01-15 08:00:01', 1, false);
        
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM chores_log WHERE chore_id = 1 AND undone = 0");
        $stmt->execute();
        $count2 = $stmt->fetchColumn();
        
        $this->assertEqual(1, $count2, "After duplicate execution, chores_log should still have 1 record");
        $this->assertEqual($logId1, $logId2, "Duplicate execution should return the same log ID");
        
        $stmt = $this->db->prepare("SELECT next_estimated_execution_time FROM chores_current WHERE chore_id = 1");
        $stmt->execute();
        $nextTimeAfter = $stmt->fetchColumn();
        
        echo "Initial next_estimated_execution_time: $nextTime\n";
        echo "After execution next_estimated_execution_time: $nextTimeAfter\n\n";
    }

    public function test2_WeeklyChoreExecution()
    {
        echo "=== Test 2: Weekly Chore Execution ===\n\n";
        
        $this->db->exec("INSERT INTO chores_log (chore_id, tracked_time, done_by_user_id, undone, skipped) VALUES (2, '2024-01-15 08:00:00', 1, 0, 0)");
        
        $stmt = $this->db->prepare("SELECT next_estimated_execution_time FROM chores_current WHERE chore_id = 2");
        $stmt->execute();
        $nextTime = $stmt->fetchColumn();
        
        echo "After execution on 2024-01-15 (Monday), next_estimated_execution_time: $nextTime\n";
        
        $logId1 = $this->choresService->TrackChore(2, '2024-01-22 08:00:00', 1, false);
        
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM chores_log WHERE chore_id = 2 AND undone = 0");
        $stmt->execute();
        $count1 = $stmt->fetchColumn();
        
        $this->assertEqual(2, $count1, "After two executions, chores_log should have 2 records");
        
        $logId2 = $this->choresService->TrackChore(2, '2024-01-22 08:00:01', 1, false);
        
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM chores_log WHERE chore_id = 2 AND undone = 0");
        $stmt->execute();
        $count2 = $stmt->fetchColumn();
        
        $this->assertEqual(2, $count2, "After duplicate execution, chores_log should still have 2 records");
    }

    public function test3_MonthlyChore_NormalDate()
    {
        echo "=== Test 3: Monthly Chore (15th) ===\n\n";
        
        $this->db->exec("INSERT INTO chores_log (chore_id, tracked_time, done_by_user_id, undone, skipped) VALUES (3, '2024-01-15 08:00:00', 1, 0, 0)");
        
        $stmt = $this->db->prepare("SELECT next_estimated_execution_time FROM chores_current WHERE chore_id = 3");
        $stmt->execute();
        $nextTime = $stmt->fetchColumn();
        
        $this->assertEqual('2024-02-15', substr($nextTime, 0, 10), "Monthly chore on 15th should next be on 2024-02-15");
    }

    public function test4_MonthlyChore_EndOfMonth_JanuaryToFebruary()
    {
        echo "=== Test 4: Monthly Chore (31st) - January to February ===\n\n";
        
        $this->db->exec("INSERT INTO chores_log (chore_id, tracked_time, done_by_user_id, undone, skipped) VALUES (4, '2024-01-31 08:00:00', 1, 0, 0)");
        
        $stmt = $this->db->prepare("SELECT next_estimated_execution_time FROM chores_current WHERE chore_id = 4");
        $stmt->execute();
        $nextTime = $stmt->fetchColumn();
        
        echo "January 31st execution. Next expected: 2024-02-29 (leap year, last day of Feb)\n";
        echo "Actual next_estimated_execution_time: $nextTime\n";
        
        $this->assertEqual('2024-02-29', substr($nextTime, 0, 10), "Monthly chore on 31st from Jan should next be on 2024-02-29 (last day of Feb), NOT March 2nd");
    }

    public function test5_DuplicateSubmissionProtection()
    {
        echo "=== Test 5: Duplicate Submission Protection ===\n\n";
        
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM chores_log WHERE chore_id = 1 AND undone = 0");
        $stmt->execute();
        $initialCount = $stmt->fetchColumn();
        
        $logId1 = $this->choresService->TrackChore(1, '2024-01-20 08:00:00', 1, false);
        
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM chores_log WHERE chore_id = 1 AND undone = 0");
        $stmt->execute();
        $count1 = $stmt->fetchColumn();
        
        $this->assertEqual($initialCount + 1, $count1, "First submission should add 1 record");
        
        $logId2 = $this->choresService->TrackChore(1, '2024-01-20 08:00:01', 1, false);
        
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM chores_log WHERE chore_id = 1 AND undone = 0");
        $stmt->execute();
        $count2 = $stmt->fetchColumn();
        
        $this->assertEqual($count1, $count2, "Duplicate submission should NOT add another record");
        $this->assertEqual($logId1, $logId2, "Duplicate submission should return the same log ID");
        
        $logId3 = $this->choresService->TrackChore(1, '2024-01-20 09:00:00', 1, false);
        
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM chores_log WHERE chore_id = 1 AND undone = 0");
        $stmt->execute();
        $count3 = $stmt->fetchColumn();
        
        $this->assertEqual($count1, $count3, "Same scheduled_execution_time, different tracked_time should still be duplicate");
    }

    public function runAllTests()
    {
        echo "========================================\n";
        echo "Running Grocy Chores Tests\n";
        echo "========================================\n\n";
        
        $this->test1_DailyChoreExecution();
        $this->test2_WeeklyChoreExecution();
        $this->test3_MonthlyChore_NormalDate();
        $this->test4_MonthlyChore_EndOfMonth_JanuaryToFebruary();
        $this->test5_DuplicateSubmissionProtection();
        
        echo "========================================\n";
        echo "Test Summary\n";
        echo "========================================\n";
        echo "Passed: {$this->passed}\n";
        echo "Failed: {$this->failed}\n";
        
        if ($this->failed > 0) {
            exit(1);
        }
        
        exit(0);
    }
}

try {
    $test = new ChoresTest();
    $test->runAllTests();
} catch (Exception $e) {
    echo "Test Error: " . $e->getMessage() . "\n";
    echo "File: " . $e->getFile() . ":" . $e->getLine() . "\n";
    echo "Trace:\n" . $e->getTraceAsString() . "\n";
    exit(1);
}
