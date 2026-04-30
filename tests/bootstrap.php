<?php

define('GROCY_DATAPATH', __DIR__ . '/../data');

if (!file_exists(GROCY_DATAPATH))
{
	mkdir(GROCY_DATAPATH, 0755, true);
}

if (!file_exists(GROCY_DATAPATH . '/settingoverrides'))
{
	mkdir(GROCY_DATAPATH . '/settingoverrides', 0755, true);
}

define('GROCY_USER_ID', 1);
define('GROCY_MODE', 'test');

require_once __DIR__ . '/../packages/autoload.php';

$configPath = GROCY_DATAPATH . '/config.php';
if (!file_exists($configPath))
{
	copy(__DIR__ . '/../config-dist.php', $configPath);
}

require_once $configPath;
require_once __DIR__ . '/../config-dist.php';

function Setting($key, $value)
{
	if (!defined('GROCY_' . $key))
	{
		define('GROCY_' . $key, $value);
	}
}

function DefaultUserSetting($key, $value)
{
}
