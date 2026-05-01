<?php

define('GROCY_DATAPATH', __DIR__ . '/data_test');
define('GROCY_BASE_PATH', '');
define('GROCY_BASE_URL', '/');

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

require_once __DIR__ . '/packages/autoload.php';
require_once __DIR__ . '/helpers/extensions.php';

echo "=== Testing Equipment File Upload/Delete Security Fixes ===\n\n";

$testsPassed = 0;
$testsFailed = 0;

function test($description, $condition) {
    global $testsPassed, $testsFailed;
    if ($condition) {
        echo "✓ PASS: $description\n";
        $testsPassed++;
    } else {
        echo "✗ FAIL: $description\n";
        $testsFailed++;
    }
}

echo "--- Test 1: IsValidFileName - Path Traversal Protection ---\n";

test("Should reject '../' in filename", IsValidFileName('../etc/passwd.txt') === false);
test("Should reject '..\\' in filename", IsValidFileName('..\\Windows\\system32.txt') === false);
test("Should reject '..' sequence", IsValidFileName('....txt') === false);
test("Should reject absolute path with drive letter", IsValidFileName('C:\\Windows\\system32.txt') === false);
test("Should reject absolute Unix path", IsValidFileName('/etc/passwd.txt') === false);
test("Should reject directory separator", IsValidFileName('path/to/file.txt') === false);
test("Should reject Windows separator", IsValidFileName('path\\to\\file.txt') === false);
test("Should reject empty filename", IsValidFileName('') === false);
test("Should reject null filename", IsValidFileName(null) === false);

test("Should accept valid filename 'document.pdf'", IsValidFileName('document.pdf') === true);
test("Should accept valid filename 'image.png'", IsValidFileName('image.png') === true);
test("Should accept valid filename 'manual_v1.0.pdf'", IsValidFileName('manual_v1.0.pdf') === true);
test("Should accept filename with numbers 'report_2024.pdf'", IsValidFileName('report_2024.pdf') === true);
test("Should accept filename with dashes 'my-file.txt'", IsValidFileName('my-file.txt') === true);

echo "\n--- Test 2: IsValidFileName - Edge Cases ---\n";

test("Should reject filename without extension", IsValidFileName('readme') === false);
test("Should reject filename starting with dot", IsValidFileName('.bashrc') === false);
test("Should reject filename with only dots", IsValidFileName('....') === false);

echo "\n--- Summary ---\n";
echo "Tests passed: $testsPassed\n";
echo "Tests failed: $testsFailed\n";

if ($testsFailed > 0) {
    exit(1);
}
exit(0);
