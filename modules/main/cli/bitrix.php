<?php
/**
 * Bitrix Framework
 * @package    bitrix
 * @subpackage main
 * @copyright  2001-2018 Bitrix
 */

/**
 * executable file example (project/bitrix/bitrix):
 * #!/usr/bin/php
 * <?php
 * $_SERVER["DOCUMENT_ROOT"] = realpath(__DIR__.'/../');
 * require_once(__DIR__.'/modules/main/dev/cli/bitrix.php');
 */

// include bitrix
require_once 'bootstrap.php';

// initialize symfony
use Bitrix\Main\DI\ServiceLocator;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;

if (class_exists(Application::class) === false)
{
	die(<<<TXT

	Symfony Console is not installed.
	Please install and configure composer in your project.
	For details see official documentation https://docs.1c-bitrix.ru/pages/get-started/composer.html


	TXT);
}

$application = new Application();
$application->setAutoExit(false);

// register  commands
$modules = \Bitrix\Main\ModuleManager::getInstalledModules();
foreach ($modules as $moduleId => $_)
{
	$config = \Bitrix\Main\Config\Configuration::getInstance($moduleId)->get('console');
	if (isset($config['commands']) && is_array($config['commands']))
	{
		if (\Bitrix\Main\Loader::includeModule($moduleId))
		{
			$moduleCommands = [];
			foreach ($config['commands'] as $commandClass)
			{
				if (is_a($commandClass, Command::class, true))
				{
					$moduleCommands[] = ServiceLocator::getInstance()->make($commandClass);
				}
			}

			$application->addCommands($moduleCommands);
		}
	}
}

// run console
$status = $application->run();

// finish bitrix application
\Bitrix\Main\Application::getInstance()->terminate($status);
