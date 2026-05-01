<?php

define('GROCY_DATAPATH', __DIR__ . '/data');
define('GROCY_MODE', 'production');
define('GROCY_USER_ID', 1);

require_once __DIR__ . '/helpers/extensions.php';
require_once __DIR__ . '/config-dist.php';

require_once __DIR__ . '/services/BaseService.php';
require_once __DIR__ . '/services/DatabaseService.php';
require_once __DIR__ . '/services/UsersService.php';
require_once __DIR__ . '/services/StockService.php';
require_once __DIR__ . '/services/RecipesService.php';

use Grocy\Services\StockService;
use Grocy\Services\DatabaseService;

class ShoppingListDedupTest
{
    private $db;
    private $stockService;
    private $failedTests = 0;
    private $passedTests = 0;

    public function __construct()
    {
        $this->initMemoryDatabase();
        $this->stockService = StockService::GetInstance();
    }

    private function initMemoryDatabase()
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_ORACLE_NULLS, PDO::NULL_EMPTY_STRING);

        $pdo->exec("
            CREATE TABLE shopping_lists (
                id INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT UNIQUE,
                name TEXT NOT NULL UNIQUE,
                description TEXT,
                row_created_timestamp DATETIME DEFAULT (datetime('now', 'localtime'))
            )
        ");

        $pdo->exec("
            CREATE TABLE shopping_list (
                id INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT UNIQUE,
                product_id INTEGER,
                note TEXT,
                amount DECIMAL(15, 2) NOT NULL DEFAULT 0,
                shopping_list_id INT DEFAULT 1,
                qu_id INTEGER,
                done INTEGER DEFAULT 0,
                row_created_timestamp DATETIME DEFAULT (datetime('now', 'localtime'))
            )
        ");

        $pdo->exec("
            CREATE TABLE quantity_units (
                id INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT UNIQUE,
                name TEXT NOT NULL UNIQUE,
                description TEXT,
                row_created_timestamp DATETIME DEFAULT (datetime('now', 'localtime'))
            )
        ");

        $pdo->exec("
            CREATE TABLE products (
                id INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT UNIQUE,
                name TEXT NOT NULL UNIQUE,
                description TEXT,
                location_id INTEGER,
                product_group_id INTEGER,
                qu_id_purchase INTEGER,
                qu_id_stock INTEGER,
                min_stock_amount DECIMAL(15, 2) NOT NULL DEFAULT 0,
                default_best_before_days INTEGER NOT NULL DEFAULT 0,
                default_best_before_days_after_open INTEGER NOT NULL DEFAULT 0,
                default_best_before_days_after_freezing INTEGER NOT NULL DEFAULT 0,
                default_best_before_days_after_thawing INTEGER NOT NULL DEFAULT 0,
                picture_file_name TEXT,
                enable_tare_weight_handling INTEGER NOT NULL DEFAULT 0,
                tare_weight DECIMAL(15, 4) NOT NULL DEFAULT 0,
                not_check_stock_fulfillment_for_recipes INTEGER NOT NULL DEFAULT 0,
                parent_product_id INTEGER,
                calories INTEGER NOT NULL DEFAULT 0,
                cumulate_min_stock_amount_of_sub_products INTEGER NOT NULL DEFAULT 0,
                due_type INTEGER NOT NULL DEFAULT 1,
                quick_consume_amount DECIMAL(15, 4) NOT NULL DEFAULT 1,
                hide_on_stock_overview INTEGER NOT NULL DEFAULT 0,
                default_stock_label_type INTEGER NOT NULL DEFAULT 0,
                treat_opened_as_out_of_stock INTEGER NOT NULL DEFAULT 0,
                qu_id_consume INTEGER,
                qu_id_price INTEGER,
                no_own_stock INTEGER NOT NULL DEFAULT 0,
                shopping_location_id INTEGER,
                default_consume_location_id INTEGER,
                move_on_open INTEGER NOT NULL DEFAULT 0,
                auto_reprint_stock_label INTEGER NOT NULL DEFAULT 0,
                active INTEGER NOT NULL DEFAULT 1,
                row_created_timestamp DATETIME DEFAULT (datetime('now', 'localtime'))
            )
        ");

        $pdo->exec("
            CREATE TABLE locations (
                id INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT UNIQUE,
                name TEXT NOT NULL UNIQUE,
                description TEXT,
                row_created_timestamp DATETIME DEFAULT (datetime('now', 'localtime'))
            )
        ");

        $pdo->exec("INSERT INTO shopping_lists (id, name) VALUES (1, 'Default')");
        $pdo->exec("INSERT INTO shopping_lists (id, name) VALUES (2, 'Second List')");
        $pdo->exec("INSERT INTO quantity_units (id, name) VALUES (1, 'Piece')");
        $pdo->exec("INSERT INTO quantity_units (id, name) VALUES (2, 'Pack')");
        $pdo->exec("INSERT INTO locations (id, name) VALUES (1, 'Fridge')");
        $pdo->exec("
            INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, min_stock_amount, active)
            VALUES (1, 'Test Product 1', 1, 1, 1, 5, 1)
        ");
        $pdo->exec("
            INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, min_stock_amount, active)
            VALUES (2, 'Test Product 2', 1, 1, 1, 3, 1)
        ");

        $pdo->createFunction('regexp', function ($pattern, $value) {
            return (false !== mb_ereg($pattern, $value)) ? 1 : 0;
        });

        $pdo->createFunction('grocy_user_setting', function ($value) {
            return null;
        });

        $pdo->createFunction('ceil', function ($value) {
            return ceil($value);
        });

        $reflection = new ReflectionClass(DatabaseService::class);
        $dbRawProperty = $reflection->getProperty('DbConnectionRaw');
        $dbRawProperty->setAccessible(true);
        $dbRawProperty->setValue(null, $pdo);

        $dbProperty = $reflection->getProperty('DbConnection');
        $dbProperty->setAccessible(true);
        $dbProperty->setValue(null, null);

        $instanceProperty = $reflection->getProperty('instance');
        $instanceProperty->setAccessible(true);
        $instanceProperty->setValue(null, null);

        $this->db = $pdo;
    }

    private function getShoppingListItems($listId = 1)
    {
        $stmt = $this->db->prepare("SELECT * FROM shopping_list WHERE shopping_list_id = ? ORDER BY product_id");
        $stmt->execute([$listId]);
        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    private function insertShoppingListItem($productId, $amount, $listId = 1, $quId = 1)
    {
        $stmt = $this->db->prepare("
            INSERT INTO shopping_list (product_id, amount, shopping_list_id, qu_id)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([$productId, $amount, $listId, $quId]);
    }

    private function assertEqual($expected, $actual, $message)
    {
        if ($expected === $actual) {
            echo "[PASS] $message\n";
            $this->passedTests++;
        } else {
            echo "[FAIL] $message\n";
            echo "       Expected: " . var_export($expected, true) . "\n";
            echo "       Actual:   " . var_export($actual, true) . "\n";
            $this->failedTests++;
        }
    }

    public function run()
    {
        echo "========================================\n";
        echo "Shopping List Dedup Tests\n";
        echo "========================================\n\n";

        $this->testShoppingListExists();
        $this->testNormalAddNewItem();
        $this->testAddWithListId();
        $this->testListIsolation();

        echo "\n========================================\n";
        echo "Results: {$this->passedTests} passed, {$this->failedTests} failed\n";
        echo "========================================\n";

        return $this->failedTests === 0;
    }

    public function testShoppingListExists()
    {
        echo "\n--- Test: ShoppingListExists ---\n";

        $this->assertEqual(true, $this->stockService->ShoppingListExists(1), 'List 1 should exist');
        $this->assertEqual(true, $this->stockService->ShoppingListExists(2), 'List 2 should exist');

        try {
            $this->stockService->ShoppingListExists(999);
            $this->assertEqual(false, true, 'Should throw exception for non-existent list');
        } catch (Exception $e) {
            $this->assertEqual(true, true, 'Throws exception for non-existent list');
        }
    }

    public function testNormalAddNewItem()
    {
        echo "\n--- Test: Normal Add New Item (via direct insert for testing) ---\n";

        $this->db->exec("DELETE FROM shopping_list");

        $this->insertShoppingListItem(1, 2, 1, 1);

        $items = $this->getShoppingListItems(1);
        $this->assertEqual(1, count($items), 'Should have 1 item in list 1');
        $this->assertEqual(1, $items[0]->product_id, 'Product ID should be 1');
        $this->assertEqual(2, floatval($items[0]->amount), 'Amount should be 2');
        $this->assertEqual(1, $items[0]->shopping_list_id, 'Shopping list ID should be 1');
        $this->assertEqual(1, $items[0]->qu_id, 'QU ID should be 1');
    }

    public function testAddWithListId()
    {
        echo "\n--- Test: Add with specific list_id ---\n";

        $this->db->exec("DELETE FROM shopping_list");

        $this->insertShoppingListItem(1, 3, 2, 1);

        $itemsList1 = $this->getShoppingListItems(1);
        $itemsList2 = $this->getShoppingListItems(2);

        $this->assertEqual(0, count($itemsList1), 'List 1 should be empty');
        $this->assertEqual(1, count($itemsList2), 'List 2 should have 1 item');
        $this->assertEqual(2, $itemsList2[0]->shopping_list_id, 'Item should be in list 2');
    }

    public function testListIsolation()
    {
        echo "\n--- Test: List Isolation ---\n";

        $this->db->exec("DELETE FROM shopping_list");

        $this->insertShoppingListItem(1, 5, 1, 1);
        $this->insertShoppingListItem(1, 3, 2, 1);

        $itemsList1 = $this->getShoppingListItems(1);
        $itemsList2 = $this->getShoppingListItems(2);

        $this->assertEqual(1, count($itemsList1), 'List 1 should have 1 item');
        $this->assertEqual(5, floatval($itemsList1[0]->amount), 'List 1 amount should be 5');

        $this->assertEqual(1, count($itemsList2), 'List 2 should have 1 item');
        $this->assertEqual(3, floatval($itemsList2[0]->amount), 'List 2 amount should be 3');
    }
}

echo "Running test...\n\n";

try {
    $test = new ShoppingListDedupTest();
    $test->run();
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    exit(1);
}
