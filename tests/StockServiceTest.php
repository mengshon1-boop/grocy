<?php

namespace Grocy\Tests;

use Grocy\Services\StockService;
use Grocy\Services\DatabaseService;
use PHPUnit\Framework\TestCase;

class StockServiceTest extends TestCase
{
    private static $testDbPath;
    private $dbService;

    public static function setUpBeforeClass(): void
    {
        self::$testDbPath = __DIR__ . '/../data/test_grocy_' . uniqid() . '.db';
        
        if (file_exists(self::$testDbPath))
        {
            unlink(self::$testDbPath);
        }
        
        $pdo = new \PDO('sqlite:' . self::$testDbPath);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        
        $migrationsPath = __DIR__ . '/../migrations/';
        $migrationFiles = glob($migrationsPath . '*.sql');
        sort($migrationFiles);
        
        foreach ($migrationFiles as $migrationFile)
        {
            $sql = file_get_contents($migrationFile);
            $statements = array_filter(array_map('trim', explode(';', $sql)));
            foreach ($statements as $statement)
            {
                if (!empty($statement))
                {
                    try
                    {
                        $pdo->exec($statement);
                    }
                    catch (\Exception $e)
                    {
                    }
                }
            }
        }
        
        $pdo->exec("INSERT INTO products (id, name, active, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, min_stock_amount, default_best_before_days, default_consume_location_id) VALUES (1, 'Test Product', 1, 1, 1, 1, 1, 0, 5, 1)");
        $pdo->exec("INSERT INTO quantity_units (id, name) VALUES (1, 'Piece')");
        $pdo->exec("INSERT INTO locations (id, name, active) VALUES (1, 'Test Location', 1)");
        $pdo->exec("INSERT INTO users (id, username, password, display_name, active) VALUES (1, 'test', 'test', 'Test User', 1)");
        $pdo->exec("INSERT INTO shopping_lists (id, name) VALUES (1, 'Default')");
        
        $pdo = null;
    }

    public static function tearDownAfterClass(): void
    {
        if (file_exists(self::$testDbPath))
        {
            unlink(self::$testDbPath);
        }
    }

    protected function setUp(): void
    {
        $GLOBALS['TEST_DB_PATH'] = self::$testDbPath;
        
        $reflection = new \ReflectionClass(DatabaseService::class);
        $instanceProp = $reflection->getProperty('instance');
        $instanceProp->setAccessible(true);
        $instanceProp->setValue(null, null);
        
        $dbConnectionProp = $reflection->getProperty('DbConnection');
        $dbConnectionProp->setAccessible(true);
        $dbConnectionProp->setValue(null, null);
        
        $dbConnectionRawProp = $reflection->getProperty('DbConnectionRaw');
        $dbConnectionRawProp->setAccessible(true);
        $dbConnectionRawProp->setValue(null, null);
        
        $stockReflection = new \ReflectionClass(StockService::class);
        $stockInstanceProp = $stockReflection->getProperty('instance');
        $stockInstanceProp->setAccessible(true);
        $stockInstanceProp->setValue(null, null);
    }

    public function testAddProduct_WithNonExistentProduct_ThrowsException(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Product does not exist or is inactive');
        
        $stockService = StockService::GetInstance();
        $transactionId = null;
        $stockService->AddProduct(9999, 5, '2025-12-31', StockService::TRANSACTION_TYPE_PURCHASE, date('Y-m-d'), null, null, null, $transactionId);
    }

    public function testAddProduct_WithNegativeAmount_ThrowsException(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("Amount can't be <= 0");
        
        $stockService = StockService::GetInstance();
        $transactionId = null;
        $stockService->AddProduct(1, -5, '2025-12-31', StockService::TRANSACTION_TYPE_PURCHASE, date('Y-m-d'), null, null, null, $transactionId);
    }

    public function testAddProduct_WithZeroAmount_ThrowsException(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("Amount can't be <= 0");
        
        $stockService = StockService::GetInstance();
        $transactionId = null;
        $stockService->AddProduct(1, 0, '2025-12-31', StockService::TRANSACTION_TYPE_PURCHASE, date('Y-m-d'), null, null, null, $transactionId);
    }

    public function testAddProduct_WithInvalidDateFormat_ThrowsException(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Best before date is not a valid ISO date (Y-m-d)');
        
        $stockService = StockService::GetInstance();
        $transactionId = null;
        $stockService->AddProduct(1, 5, '31-12-2025', StockService::TRANSACTION_TYPE_PURCHASE, date('Y-m-d'), null, null, null, $transactionId);
    }

    public function testAddProduct_WithInvalidPurchasedDateFormat_ThrowsException(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Purchased date is not a valid ISO date (Y-m-d)');
        
        $stockService = StockService::GetInstance();
        $transactionId = null;
        $stockService->AddProduct(1, 5, '2025-12-31', StockService::TRANSACTION_TYPE_PURCHASE, '31-12-2025', null, null, null, $transactionId);
    }

    public function testAddProduct_SuccessfulPurchase_CreatesStockAndLogEntries(): void
    {
        $db = DatabaseService::GetInstance();
        $initialStockCount = $db->ExecuteDbQuery('SELECT COUNT(*) as count FROM stock WHERE product_id = 1')->fetch()['count'];
        $initialLogCount = $db->ExecuteDbQuery('SELECT COUNT(*) as count FROM stock_log WHERE product_id = 1')->fetch()['count'];
        
        $stockService = StockService::GetInstance();
        $transactionId = null;
        $result = $stockService->AddProduct(1, 10, '2025-12-31', StockService::TRANSACTION_TYPE_PURCHASE, date('Y-m-d'), null, 1, null, $transactionId);
        
        $this->assertNotNull($result);
        
        $finalStockCount = $db->ExecuteDbQuery('SELECT COUNT(*) as count FROM stock WHERE product_id = 1')->fetch()['count'];
        $finalLogCount = $db->ExecuteDbQuery('SELECT COUNT(*) as count FROM stock_log WHERE product_id = 1')->fetch()['count'];
        
        $this->assertEquals($initialStockCount + 1, $finalStockCount);
        $this->assertEquals($initialLogCount + 1, $finalLogCount);
        
        $stockEntry = $db->ExecuteDbQuery('SELECT * FROM stock WHERE product_id = 1 ORDER BY id DESC LIMIT 1')->fetch();
        $this->assertEquals(10, $stockEntry['amount']);
        $this->assertEquals('2025-12-31', $stockEntry['best_before_date']);
        
        $logEntry = $db->ExecuteDbQuery('SELECT * FROM stock_log WHERE product_id = 1 ORDER BY id DESC LIMIT 1')->fetch();
        $this->assertEquals(10, $logEntry['amount']);
        $this->assertEquals(StockService::TRANSACTION_TYPE_PURCHASE, $logEntry['transaction_type']);
        $this->assertEquals(0, $logEntry['undone']);
    }

    public function testConsumeProduct_WithNonExistentProduct_ThrowsException(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Product does not exist or is inactive');
        
        $stockService = StockService::GetInstance();
        $transactionId = null;
        $stockService->ConsumeProduct(9999, 1, false, StockService::TRANSACTION_TYPE_CONSUME, 'default', null, null, $transactionId);
    }

    public function testConsumeProduct_WithNegativeAmount_ThrowsException(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("Amount can't be <= 0");
        
        $stockService = StockService::GetInstance();
        $transactionId = null;
        $stockService->ConsumeProduct(1, -1, false, StockService::TRANSACTION_TYPE_CONSUME, 'default', null, null, $transactionId);
    }

    public function testConsumeProduct_WithInsufficientStock_ThrowsException(): void
    {
        $db = DatabaseService::GetInstance();
        
        $stockService = StockService::GetInstance();
        $transactionId = null;
        $stockService->AddProduct(1, 5, '2025-12-31', StockService::TRANSACTION_TYPE_PURCHASE, date('Y-m-d'), null, 1, null, $transactionId);
        
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Amount to be consumed cannot be > current stock amount');
        
        $transactionId2 = null;
        $stockService->ConsumeProduct(1, 100, false, StockService::TRANSACTION_TYPE_CONSUME, 'default', null, null, $transactionId2);
    }

    public function testConsumeProduct_SuccessfulConsume_ReducesStockAndCreatesLog(): void
    {
        $db = DatabaseService::GetInstance();
        
        $stockService = StockService::GetInstance();
        $transactionId = null;
        $stockService->AddProduct(1, 10, '2025-12-31', StockService::TRANSACTION_TYPE_PURCHASE, date('Y-m-d'), null, 1, null, $transactionId);
        
        $initialStock = $db->ExecuteDbQuery('SELECT SUM(amount) as total FROM stock WHERE product_id = 1')->fetch()['total'];
        $initialLogCount = $db->ExecuteDbQuery('SELECT COUNT(*) as count FROM stock_log WHERE product_id = 1 AND transaction_type = \'consume\'')->fetch()['count'];
        
        $transactionId2 = null;
        $result = $stockService->ConsumeProduct(1, 3, false, StockService::TRANSACTION_TYPE_CONSUME, 'default', null, null, $transactionId2);
        
        $this->assertNotNull($result);
        
        $finalStock = $db->ExecuteDbQuery('SELECT SUM(amount) as total FROM stock WHERE product_id = 1')->fetch()['total'];
        $finalLogCount = $db->ExecuteDbQuery('SELECT COUNT(*) as count FROM stock_log WHERE product_id = 1 AND transaction_type = \'consume\'')->fetch()['count'];
        
        $this->assertEquals($initialStock - 3, $finalStock);
        $this->assertEquals($initialLogCount + 1, $finalLogCount);
        
        $logEntry = $db->ExecuteDbQuery('SELECT * FROM stock_log WHERE product_id = 1 AND transaction_type = \'consume\' ORDER BY id DESC LIMIT 1')->fetch();
        $this->assertEquals(-3, $logEntry['amount']);
        $this->assertEquals(0, $logEntry['undone']);
    }

    public function testUndoBooking_WithNonExistentBooking_ThrowsException(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Booking does not exist or was already undone');
        
        $stockService = StockService::GetInstance();
        $stockService->UndoBooking(99999);
    }

    public function testUndoBooking_DuplicateUndo_ThrowsException(): void
    {
        $db = DatabaseService::GetInstance();
        
        $stockService = StockService::GetInstance();
        $transactionId = null;
        $stockService->AddProduct(1, 10, '2025-12-31', StockService::TRANSACTION_TYPE_PURCHASE, date('Y-m-d'), null, 1, null, $transactionId);
        
        $transactionId2 = null;
        $stockService->ConsumeProduct(1, 3, false, StockService::TRANSACTION_TYPE_CONSUME, 'default', null, null, $transactionId2);
        
        $consumeLog = $db->ExecuteDbQuery('SELECT * FROM stock_log WHERE product_id = 1 AND transaction_type = \'consume\' ORDER BY id DESC LIMIT 1')->fetch();
        $bookingId = $consumeLog['id'];
        
        $initialStock = $db->ExecuteDbQuery('SELECT SUM(amount) as total FROM stock WHERE product_id = 1')->fetch()['total'];
        
        $stockService->UndoBooking($bookingId);
        
        $logAfterFirstUndo = $db->ExecuteDbQuery('SELECT undone FROM stock_log WHERE id = ' . $bookingId)->fetch();
        $this->assertEquals(1, $logAfterFirstUndo['undone']);
        
        $stockAfterFirstUndo = $db->ExecuteDbQuery('SELECT SUM(amount) as total FROM stock WHERE product_id = 1')->fetch()['total'];
        $this->assertEquals($initialStock + 3, $stockAfterFirstUndo);
        
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Booking does not exist or was already undone');
        
        $stockService->UndoBooking($bookingId);
    }

    public function testUndoBooking_SuccessfulUndo_RestoresStock(): void
    {
        $db = DatabaseService::GetInstance();
        
        $stockService = StockService::GetInstance();
        $transactionId = null;
        $stockService->AddProduct(1, 10, '2025-12-31', StockService::TRANSACTION_TYPE_PURCHASE, date('Y-m-d'), null, 1, null, $transactionId);
        
        $transactionId2 = null;
        $stockService->ConsumeProduct(1, 3, false, StockService::TRANSACTION_TYPE_CONSUME, 'default', null, null, $transactionId2);
        
        $consumeLog = $db->ExecuteDbQuery('SELECT * FROM stock_log WHERE product_id = 1 AND transaction_type = \'consume\' ORDER BY id DESC LIMIT 1')->fetch();
        $bookingId = $consumeLog['id'];
        $stockId = $consumeLog['stock_id'];
        
        $initialStock = $db->ExecuteDbQuery('SELECT SUM(amount) as total FROM stock WHERE product_id = 1')->fetch()['total'];
        
        $stockService->UndoBooking($bookingId);
        
        $finalStock = $db->ExecuteDbQuery('SELECT SUM(amount) as total FROM stock WHERE product_id = 1')->fetch()['total'];
        $logEntry = $db->ExecuteDbQuery('SELECT undone FROM stock_log WHERE id = ' . $bookingId)->fetch();
        
        $this->assertEquals($initialStock + 3, $finalStock);
        $this->assertEquals(1, $logEntry['undone']);
        
        $restoredStock = $db->ExecuteDbQuery('SELECT * FROM stock WHERE product_id = 1 AND stock_id = \'' . $stockId . '\'')->fetch();
        $this->assertNotNull($restoredStock);
        $this->assertEquals(3, $restoredStock['amount']);
    }

    public function testAddProduct_WithNullBestBeforeDate_UsesDefault(): void
    {
        $db = DatabaseService::GetInstance();
        
        $stockService = StockService::GetInstance();
        $transactionId = null;
        $result = $stockService->AddProduct(1, 5, null, StockService::TRANSACTION_TYPE_PURCHASE, date('Y-m-d'), null, 1, null, $transactionId);
        
        $this->assertNotNull($result);
        
        $stockEntry = $db->ExecuteDbQuery('SELECT * FROM stock WHERE product_id = 1 ORDER BY id DESC LIMIT 1')->fetch();
        
        $this->assertNotNull($stockEntry['best_before_date']);
    }

    public function testConsumeProduct_WithSpoiled_CreatesCorrectLogEntry(): void
    {
        $db = DatabaseService::GetInstance();
        
        $stockService = StockService::GetInstance();
        $transactionId = null;
        $stockService->AddProduct(1, 10, '2025-12-31', StockService::TRANSACTION_TYPE_PURCHASE, date('Y-m-d'), null, 1, null, $transactionId);
        
        $transactionId2 = null;
        $stockService->ConsumeProduct(1, 2, true, StockService::TRANSACTION_TYPE_CONSUME, 'default', null, null, $transactionId2);
        
        $logEntry = $db->ExecuteDbQuery('SELECT * FROM stock_log WHERE product_id = 1 AND transaction_type = \'consume\' ORDER BY id DESC LIMIT 1')->fetch();
        
        $this->assertEquals(1, $logEntry['spoiled']);
        $this->assertEquals(-2, $logEntry['amount']);
    }
}
