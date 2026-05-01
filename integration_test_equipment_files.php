<?php

error_reporting(E_ALL);
ini_set('display_errors', 1);

define('GROCY_DATAPATH', __DIR__ . '/data_test_integration');
define('GROCY_BASE_PATH', '');
define('GROCY_BASE_URL', '/');
define('GROCY_MODE', 'dev');
define('GROCY_DEFAULT_LOCALE', 'en');
define('GROCY_DISABLE_AUTH', true);
define('GROCY_USER_ID', 1);
define('GROCY_LOCALE', 'en');
define('GROCY_AUTHENTICATED', true);

$GLOBALS['__settings'] = [];
$GLOBALS['__default_user_settings'] = [];

function Setting($name, $value)
{
    $GLOBALS['__settings'][$name] = $value;
}

function DefaultUserSetting($name, $value)
{
    $GLOBALS['__default_user_settings'][$name] = $value;
}

require_once __DIR__ . '/config-dist.php';

if (!file_exists(GROCY_DATAPATH)) {
    mkdir(GROCY_DATAPATH, 0755, true);
}

$configFile = GROCY_DATAPATH . '/config.php';
if (!file_exists($configFile)) {
    $configContent = <<<'EOF'
<?php
Setting('MODE', 'dev');
Setting('DEFAULT_LOCALE', 'en');
Setting('BASE_PATH', '');
Setting('BASE_URL', '/');
Setting('CURRENCY', 'USD');
Setting('ENERGY_UNIT', 'kcal');
EOF;
    file_put_contents($configFile, $configContent);
}

$viewCachePath = GROCY_DATAPATH . '/viewcache';
if (!file_exists($viewCachePath)) {
    mkdir($viewCachePath, 0755, true);
}

$storagePath = GROCY_DATAPATH . '/storage';
if (!file_exists($storagePath)) {
    mkdir($storagePath, 0755, true);
}

require_once __DIR__ . '/packages/autoload.php';
require_once __DIR__ . '/helpers/extensions.php';

use Grocy\Services\DatabaseService;
use Grocy\Services\DatabaseMigrationService;
use Grocy\Services\FilesService;
use Grocy\Services\UserfieldsService;

echo "=== Grocy Equipment File Upload/Delete Integration Test ===\n\n";

$testsPassed = 0;
$testsFailed = 0;
$testLog = [];

function logTest($description, $condition, $extra = '')
{
    global $testsPassed, $testsFailed, $testLog;
    if ($condition) {
        echo "✓ PASS: $description\n";
        $testsPassed++;
        $testLog[] = ['PASS', $description, $extra];
    } else {
        echo "✗ FAIL: $description\n";
        if ($extra) {
            echo "  Details: $extra\n";
        }
        $testsFailed++;
        $testLog[] = ['FAIL', $description, $extra];
    }
}

function cleanup()
{
    $dbFile = GROCY_DATAPATH . '/grocy.db';
    if (file_exists($dbFile)) {
        unlink($dbFile);
    }
    
    $storagePath = GROCY_DATAPATH . '/storage';
    if (file_exists($storagePath)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($storagePath, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file->isDir()) {
                rmdir($file->getRealPath());
            } else {
                unlink($file->getRealPath());
            }
        }
    }
    
    $viewCachePath = GROCY_DATAPATH . '/viewcache';
    if (file_exists($viewCachePath)) {
        $files = scandir($viewCachePath);
        foreach ($files as $file) {
            if ($file !== '.' && $file !== '..') {
                $fullPath = $viewCachePath . '/' . $file;
                if (is_file($fullPath)) {
                    unlink($fullPath);
                }
            }
        }
    }
}

cleanup();

echo "--- Phase 1: Initialize Test Database ---\n";
try {
    $dbService = DatabaseService::GetInstance();
    $migrationService = DatabaseMigrationService::GetInstance();
    $migrationService->MigrateDatabase();
    echo "✓ Database initialized and migrations applied\n";
} catch (Exception $e) {
    echo "✗ Failed to initialize database: " . $e->getMessage() . "\n";
    exit(1);
}

$db = $dbService->GetDbConnection();

echo "\n--- Phase 2: Test IsValidFileName (Illegal Filename Protection) ---\n";

$illegalFilenames = [
    ['../etc/passwd.txt', 'Path traversal with ..'],
    ['..\\Windows\\system32.txt', 'Windows path traversal'],
    ['....txt', 'Multiple dots'],
    ['C:\\Windows\\system32.txt', 'Windows absolute path'],
    ['/etc/passwd.txt', 'Unix absolute path'],
    ['path/to/file.txt', 'Forward slash separator'],
    ['path\\to\\file.txt', 'Backslash separator'],
    ['', 'Empty string'],
    [null, 'Null value'],
];

foreach ($illegalFilenames as $test) {
    list($filename, $description) = $test;
    $result = IsValidFileName($filename);
    logTest("IsValidFileName rejects: $description", $result === false, "filename=" . var_export($filename, true));
}

$legalFilenames = [
    ['document.pdf', 'Normal PDF'],
    ['image.png', 'Normal image'],
    ['manual_v1.0.pdf', 'Version in name'],
    ['report_2024.pdf', 'Underscore'],
    ['my-file.txt', 'Dash'],
    ['a1b2c3.jpg', 'Mixed alphanumeric'],
];

foreach ($legalFilenames as $test) {
    list($filename, $description) = $test;
    $result = IsValidFileName($filename);
    logTest("IsValidFileName accepts: $description", $result === true, "filename=" . var_export($filename, true));
}

echo "\n--- Phase 3: Test FilesService - File Creation and Path Resolution ---\n";

$filesService = FilesService::GetInstance();

$testFileName = 'test_manual_' . time() . '.pdf';
$testGroup = 'equipmentmanuals';

$filePath = $filesService->GetFilePath($testGroup, $testFileName);
logTest("GetFilePath returns valid path", 
    strpos($filePath, $testGroup) !== false && strpos($filePath, $testFileName) !== false,
    "path=$filePath");

$testContent = '%PDF-1.4 test content';
file_put_contents($filePath, $testContent);
logTest("File created successfully", file_exists($filePath), "path=$filePath");

echo "\n--- Phase 4: Test Database Operations - Equipment Creation ---\n";

try {
    $equipmentRow = $db->equipment()->createRow([
        'name' => 'Test Equipment 1',
        'description' => 'Test equipment for integration testing',
        'instruction_manual_file_name' => $testFileName,
    ]);
    $equipmentRow->save();
    $equipmentId1 = $db->lastInsertId();
    logTest("Equipment 1 created with manual reference", $equipmentId1 > 0, "id=$equipmentId1");
} catch (Exception $e) {
    logTest("Equipment 1 created", false, "Error: " . $e->getMessage());
}

echo "\n--- Phase 5: Test File Reference Counting ---\n";

$refCount = $filesService->CountFileReferences($testGroup, $testFileName);
logTest("CountFileReferences returns 1 for single equipment", $refCount === 1, "count=$refCount");

try {
    $equipmentRow2 = $db->equipment()->createRow([
        'name' => 'Test Equipment 2',
        'description' => 'Another test equipment using same file',
        'instruction_manual_file_name' => $testFileName,
    ]);
    $equipmentRow2->save();
    $equipmentId2 = $db->lastInsertId();
    logTest("Equipment 2 created with SAME manual reference", $equipmentId2 > 0, "id=$equipmentId2");
} catch (Exception $e) {
    logTest("Equipment 2 created", false, "Error: " . $e->getMessage());
}

$refCount2 = $filesService->CountFileReferences($testGroup, $testFileName);
logTest("CountFileReferences returns 2 for two equipments", $refCount2 === 2, "count=$refCount2");

echo "\n--- Phase 6: Test Safe File Deletion (DeleteFileIfNotReferenced) ---\n";

logTest("File exists before safe delete", file_exists($filePath), "path=$filePath");

$deleted = $filesService->DeleteFileIfNotReferenced($testGroup, $testFileName);
logTest("DeleteFileIfNotReferenced returns false when file is referenced", $deleted === false, "deleted=" . var_export($deleted, true));

logTest("File still exists after safe delete (when referenced)", file_exists($filePath), "path=$filePath");

echo "\n--- Phase 7: Test Userfields (File/Image types) ---\n";

try {
    $userfieldRow = $db->userfields()->createRow([
        'entity' => 'equipment',
        'name' => 'test_document',
        'caption' => 'Test Document',
        'type' => UserfieldsService::USERFIELD_TYPE_FILE,
        'show_in_list' => 0,
        'sort_number' => 1,
    ]);
    $userfieldRow->save();
    $userfieldId = $db->lastInsertId();
    logTest("File type userfield created", $userfieldId > 0, "id=$userfieldId");
} catch (Exception $e) {
    logTest("Userfield created", false, "Error: " . $e->getMessage());
}

$userfieldFileName = 'userfield_doc_' . time() . '.pdf';
$userfieldFilePath = $filesService->GetFilePath('userfiles', $userfieldFileName);
file_put_contents($userfieldFilePath, 'Userfield test content');
logTest("Userfield file created", file_exists($userfieldFilePath), "path=$userfieldFilePath");

$encodedFileName = base64_encode($userfieldFileName);
$encodedDisplayName = base64_encode('My Document.pdf');
$userfieldValue = $encodedFileName . '_' . $encodedDisplayName;

try {
    $userfieldValueRow = $db->userfield_values()->createRow([
        'field_id' => $userfieldId,
        'object_id' => $equipmentId1,
        'value' => $userfieldValue,
    ]);
    $userfieldValueRow->save();
    logTest("Userfield value with file reference created", true, "value=$userfieldValue");
} catch (Exception $e) {
    logTest("Userfield value created", false, "Error: " . $e->getMessage());
}

$userfileRefCount = $filesService->CountFileReferences('userfiles', $userfieldFileName);
logTest("CountFileReferences for userfiles returns 1", $userfileRefCount === 1, "count=$userfileRefCount");

echo "\n--- Phase 8: Test Cascade Trigger (cascade_equipment_removal) ---\n";

try {
    $beforeCount = $db->userfield_values()->where('object_id = :1', $equipmentId1)->count();
    logTest("userfield_values exists before equipment delete", $beforeCount === 1, "beforeCount=$beforeCount");

    $equipmentToDelete = $db->equipment($equipmentId1);
    if ($equipmentToDelete) {
        $equipmentToDelete->delete();
        logTest("Equipment 1 deleted from database", true, "id=$equipmentId1");
    } else {
        logTest("Equipment 1 deleted", false, "Equipment not found");
    }

    $afterCount = $db->userfield_values()->where('object_id = :1', $equipmentId1)->count();
    logTest("userfield_values cascaded after equipment delete", $afterCount === 0, "afterCount=$afterCount");
} catch (Exception $e) {
    logTest("Cascade trigger test", false, "Error: " . $e->getMessage());
}

echo "\n--- Phase 9: Verify File Not Deleted When Still Referenced ---\n";

logTest("Main manual file still exists (Equipment 2 still references it)", 
    file_exists($filePath), "path=$filePath");

$refCount3 = $filesService->CountFileReferences($testGroup, $testFileName);
logTest("CountFileReferences now 1 (only Equipment 2 references)", $refCount3 === 1, "count=$refCount3");

$userfileRefCount2 = $filesService->CountFileReferences('userfiles', $userfieldFileName);
logTest("CountFileReferences for userfiles now 0 (equipment 1 deleted)", $userfileRefCount2 === 0, "count=$userfileRefCount2");

$deleted2 = $filesService->DeleteFileIfNotReferenced('userfiles', $userfieldFileName);
logTest("DeleteFileIfNotReferenced returns true when no references", $deleted2 === true, "deleted=" . var_export($deleted2, true));

logTest("Userfield file deleted after no more references", 
    !file_exists($userfieldFilePath), "path=$userfieldFilePath");

echo "\n--- Phase 10: Clean Up Tests ---\n";

try {
    $equipment2 = $db->equipment($equipmentId2);
    if ($equipment2) {
        $equipment2->delete();
    }
    $refCount4 = $filesService->CountFileReferences($testGroup, $testFileName);
    logTest("CountFileReferences 0 after Equipment 2 delete", $refCount4 === 0, "count=$refCount4");

    $deleted3 = $filesService->DeleteFileIfNotReferenced($testGroup, $testFileName);
    logTest("DeleteFileIfNotReferenced returns true", $deleted3 === true, "deleted=" . var_export($deleted3, true));

    logTest("Main manual file deleted after all references removed", 
        !file_exists($filePath), "path=$filePath");
} catch (Exception $e) {
    logTest("Final cleanup test", false, "Error: " . $e->getMessage());
}

echo "\n=== Test Summary ===\n";
echo "Total Tests: " . ($testsPassed + $testsFailed) . "\n";
echo "Passed: $testsPassed\n";
echo "Failed: $testsFailed\n";

if ($testsFailed > 0) {
    echo "\n=== Failed Tests Details ===\n";
    foreach ($testLog as $entry) {
        if ($entry[0] === 'FAIL') {
            echo "✗ " . $entry[1] . "\n";
            if ($entry[2]) {
                echo "  " . $entry[2] . "\n";
            }
        }
    }
    exit(1);
}

echo "\n✓ All tests passed!\n";
exit(0);
