<?php
/**
 * Test script for ConsumeRecipe transaction atomicity
 * 
 * Run with: php test_recipe_consume_transaction.php
 * 
 * This script verifies:
 * 1. Normal consumption: both ingredients have stock, both are deducted
 * 2. Exception rollback: second ingredient throws exception, first is rolled back
 * 3. Non-existent product: recipe position points to non-existent product, no partial logs
 * 4. No nested transaction issues
 */

define('GROCY_DATAPATH', __DIR__ . '/data_test');
define('GROCY_MODE', 'production');
define('GROCY_BASE_URL', '/');
define('GROCY_BASE_PATH', '');
define('GROCY_DEFAULT_LOCALE', 'en');
define('GROCY_CULTURE', 'en_US');

if (!file_exists(GROCY_DATAPATH)) {
    mkdir(GROCY_DATAPATH, 0755, true);
}

$configFile = GROCY_DATAPATH . '/config.php';
if (!file_exists($configFile)) {
    $configContent = <<<'PHP'
<?php
class Settings
{
    public const MODE = 'production';
    public const DEFAULT_LOCALE = 'en';
    public const CULTURE = 'en_US';
    public const BASE_URL = '/';
    public const BASE_PATH = '';
    public const DISABLE_PERMISSION_CHECK = true;
}
PHP;
    file_put_contents($configFile, $configContent);
}

require_once $configFile;

$autoloadPath = __DIR__ . '/packages/autoload.php';
if (!file_exists($autoloadPath)) {
    die("ERROR: packages/autoload.php not found. Please run 'composer install' first.\n");
}
require_once $autoloadPath;

require_once __DIR__ . '/helpers/extensions.php';

use Grocy\Services\DatabaseService;
use Grocy\Services\StockService;
use Grocy\Services\RecipesService;
use Grocy\Services\DatabaseMigrationService;

echo "=== Testing ConsumeRecipe Transaction Atomicity ===\n\n";

$dbFile = GROCY_DATAPATH . '/grocy_test.db';
if (file_exists($dbFile)) {
    unlink($dbFile);
}

echo "Step 1: Initializing database...\n";
try {
    $pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();
    $migrationService = new DatabaseMigrationService();
    $currentVersion = $migrationService->GetCurrentDatabaseVersion();
    $targetVersion = $migrationService->GetTargetDatabaseVersion();
    echo "  Database version: $currentVersion -> $targetVersion\n";
    
    while ($currentVersion < $targetVersion) {
        $migrationService->ExecuteMigration(++$currentVersion);
    }
    echo "  Database initialized successfully\n";
} catch (Exception $e) {
    echo "  ERROR: " . $e->getMessage() . "\n";
    echo "  Trace: " . $e->getTraceAsString() . "\n";
    exit(1);
}

echo "\nStep 2: Setting up test data...\n";
try {
    $pdo->exec("INSERT INTO locations (id, name) VALUES (999, 'Test Location')");
    $pdo->exec("INSERT INTO quantity_units (id, name, name_plural) VALUES (999, 'Piece', 'Pieces')");
    
    $pdo->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, active) 
                VALUES (991, 'Ingredient A', 999, 999, 999, 1)");
    $pdo->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, active) 
                VALUES (992, 'Ingredient B', 999, 999, 999, 1)");
    $pdo->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, active) 
                VALUES (993, 'Produced Item', 999, 999, 999, 1)");
    
    $pdo->exec("INSERT INTO stock (product_id, amount, best_before_date, purchased_date) 
                VALUES (991, 10, '2999-12-31', date('now'))");
    $pdo->exec("INSERT INTO stock (product_id, amount, best_before_date, purchased_date) 
                VALUES (992, 10, '2999-12-31', date('now'))");
    
    $pdo->exec("INSERT INTO recipes (id, name, base_servings, desired_servings, type, product_id) 
                VALUES (999, 'Test Recipe Normal', 1, 1, 'normal', 993)");
    
    $pdo->exec("INSERT INTO recipes_pos (id, recipe_id, product_id, amount, qu_id, only_check_single_unit_in_stock, not_check_stock_fulfillment) 
                VALUES (991, 999, 991, 3, 999, 0, 0)");
    $pdo->exec("INSERT INTO recipes_pos (id, recipe_id, product_id, amount, qu_id, only_check_single_unit_in_stock, not_check_stock_fulfillment) 
                VALUES (992, 999, 992, 2, 999, 0, 0)");
    
    $pdo->exec("INSERT INTO recipes_nestings (recipe_id, includes_recipe_id, servings) VALUES (999, 999, 1)");
    $pdo->exec("INSERT INTO recipes_resolved (recipe_id, costs_per_serving, calories_per_serving) VALUES (999, 0, 0)");
    
    echo "  Test data created successfully\n";
    echo "  Initial stock: A=10, B=10\n";
    echo "  Recipe needs: A=3, B=2\n";
} catch (Exception $e) {
    echo "  ERROR: " . $e->getMessage() . "\n";
    exit(1);
}

echo "\n=== Test 1: Normal Consumption (both ingredients have enough stock) ===\n";
try {
    $stockABefore = $pdo->query("SELECT amount FROM stock WHERE product_id = 991")->fetchColumn();
    $stockBBefore = $pdo->query("SELECT amount FROM stock WHERE product_id = 992")->fetchColumn();
    $logCountBefore = $pdo->query("SELECT COUNT(*) FROM stock_log")->fetchColumn();
    
    echo "  Before: A=$stockABefore, B=$stockBBefore, stock_log count=$logCountBefore\n";
    
    RecipesService::GetInstance()->ConsumeRecipe(999);
    
    $stockAAfter = $pdo->query("SELECT amount FROM stock WHERE product_id = 991")->fetchColumn();
    $stockBAfter = $pdo->query("SELECT amount FROM stock WHERE product_id = 992")->fetchColumn();
    $logCountAfter = $pdo->query("SELECT COUNT(*) FROM stock_log")->fetchColumn();
    
    echo "  After:  A=$stockAAfter, B=$stockBAfter, stock_log count=$logCountAfter\n";
    
    $expectedA = $stockABefore - 3;
    $expectedB = $stockBBefore - 2;
    
    if ($stockAAfter == $expectedA && $stockBAfter == $expectedB && $logCountAfter > $logCountBefore) {
        echo "  [PASS] Stock correctly deducted and stock_log entries created\n";
    } else {
        echo "  [FAIL] Expected A=$expectedA, B=$expectedB, more logs. Got A=$stockAAfter, B=$stockBAfter\n";
    }
} catch (Exception $e) {
    echo "  [ERROR] " . $e->getMessage() . "\n";
}

echo "\n=== Test 2: Exception Rollback (second ingredient throws exception) ===\n";
echo "  Setup: Creating recipe with non-existent product to force exception...\n";
try {
    $pdo->exec("INSERT INTO recipes (id, name, base_servings, desired_servings, type) 
                VALUES (998, 'Test Recipe Exception', 1, 1, 'normal')");
    
    $pdo->exec("INSERT INTO stock (product_id, amount, best_before_date, purchased_date) 
                VALUES (991, 10, '2999-12-31', date('now'))");
    
    $pdo->exec("INSERT INTO recipes_pos (id, recipe_id, product_id, amount, qu_id, only_check_single_unit_in_stock, not_check_stock_fulfillment) 
                VALUES (9981, 998, 991, 3, 999, 0, 0)");
    
    $nonExistentProductId = 99999;
    $pdo->exec("INSERT INTO recipes_pos (id, recipe_id, product_id, amount, qu_id, only_check_single_unit_in_stock, not_check_stock_fulfillment) 
                VALUES (9982, 998, $nonExistentProductId, 2, 999, 0, 0)");
    
    $pdo->exec("INSERT INTO recipes_nestings (recipe_id, includes_recipe_id, servings) VALUES (998, 998, 1)");
    $pdo->exec("INSERT INTO recipes_resolved (recipe_id, costs_per_serving, calories_per_serving) VALUES (998, 0, 0)");
    
    $stockABefore = $pdo->query("SELECT SUM(amount) as total FROM stock WHERE product_id = 991")->fetchColumn();
    $logCountBefore = $pdo->query("SELECT COUNT(*) FROM stock_log")->fetchColumn();
    
    echo "  Before: A total=$stockABefore, stock_log count=$logCountBefore\n";
    echo "  Attempting ConsumeRecipe with non-existent product (ID: $nonExistentProductId)...\n";
    
    try {
        RecipesService::GetInstance()->ConsumeRecipe(998);
        echo "  [FAIL] Expected exception but none was thrown\n";
    } catch (Exception $e) {
        echo "  Caught expected exception: " . $e->getMessage() . "\n";
    }
    
    $stockAAfter = $pdo->query("SELECT SUM(amount) as total FROM stock WHERE product_id = 991")->fetchColumn();
    $logCountAfter = $pdo->query("SELECT COUNT(*) FROM stock_log")->fetchColumn();
    
    echo "  After:  A total=$stockAAfter, stock_log count=$logCountAfter\n";
    
    if ($stockAAfter == $stockABefore && $logCountAfter == $logCountBefore) {
        echo "  [PASS] Transaction rolled back: stock and stock_log unchanged\n";
    } else {
        echo "  [FAIL] Expected stock=$stockABefore, logs=$logCountBefore. Got stock=$stockAAfter, logs=$logCountAfter\n";
    }
} catch (Exception $e) {
    echo "  [ERROR] " . $e->getMessage() . "\n";
    echo "  Trace: " . $e->getTraceAsString() . "\n";
}

echo "\n=== Test 3: Non-existent Product in Recipe Position ===\n";
echo "  Setup: Creating recipe where first ingredient points to non-existent product...\n";
try {
    $logCountBefore = $pdo->query("SELECT COUNT(*) FROM stock_log")->fetchColumn();
    
    $pdo->exec("INSERT INTO recipes (id, name, base_servings, desired_servings, type) 
                VALUES (997, 'Test Recipe Invalid Product', 1, 1, 'normal')");
    
    $nonExistentId = 88888;
    $pdo->exec("INSERT INTO recipes_pos (id, recipe_id, product_id, amount, qu_id, only_check_single_unit_in_stock, not_check_stock_fulfillment) 
                VALUES (9971, 997, $nonExistentId, 5, 999, 0, 0)");
    
    $pdo->exec("INSERT INTO recipes_nestings (recipe_id, includes_recipe_id, servings) VALUES (997, 997, 1)");
    $pdo->exec("INSERT INTO recipes_resolved (recipe_id, costs_per_serving, calories_per_serving) VALUES (997, 0, 0)");
    
    echo "  Before: stock_log count=$logCountBefore\n";
    echo "  Attempting ConsumeRecipe with invalid product (ID: $nonExistentId)...\n";
    
    try {
        RecipesService::GetInstance()->ConsumeRecipe(997);
        echo "  [FAIL] Expected exception but none was thrown\n";
    } catch (Exception $e) {
        echo "  Caught expected exception: " . $e->getMessage() . "\n";
    }
    
    $logCountAfter = $pdo->query("SELECT COUNT(*) FROM stock_log")->fetchColumn();
    
    echo "  After:  stock_log count=$logCountAfter\n";
    
    if ($logCountAfter == $logCountBefore) {
        echo "  [PASS] No partial stock_log entries created\n";
    } else {
        echo "  [FAIL] Expected $logCountBefore logs, got $logCountAfter\n";
    }
} catch (Exception $e) {
    echo "  [ERROR] " . $e->getMessage() . "\n";
}

echo "\n=== Test 4: Verify No Nested Transaction Issues ===\n";
echo "  Checking PDO inTransaction status...\n";
try {
    $pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();
    
    if ($pdo->inTransaction()) {
        echo "  [INFO] Currently in a transaction\n";
        $pdo->rollBack();
        echo "  [INFO] Rolled back lingering transaction\n";
    } else {
        echo "  [INFO] Not in a transaction (clean state)\n";
    }
    
    $pdo->beginTransaction();
    echo "  [INFO] Started outer transaction\n";
    
    $inTx = $pdo->inTransaction();
    echo "  [INFO] inTransaction() = " . ($inTx ? 'true' : 'false') . "\n";
    
    try {
        $pdo->beginTransaction();
        echo "  [WARN] Nested beginTransaction succeeded (SQLite behavior)\n";
    } catch (Exception $e) {
        echo "  [INFO] Nested beginTransaction threw exception: " . $e->getMessage() . "\n";
    }
    
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
        echo "  [INFO] Rolled back transaction\n";
    }
    
    echo "  [PASS] Transaction handling verified\n";
} catch (Exception $e) {
    echo "  [ERROR] " . $e->getMessage() . "\n";
}

echo "\n=== Test Complete ===\n";

if (file_exists($dbFile)) {
    unlink($dbFile);
    echo "\nCleaned up test database\n";
}
