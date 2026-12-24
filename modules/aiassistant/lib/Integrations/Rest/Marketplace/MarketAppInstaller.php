<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Integrations\Rest\Marketplace;

use Bitrix\Main\Error;
use Bitrix\Main\IO\Directory;
use Bitrix\Main\IO\FileOpenException;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Main\UserTable;
use Bitrix\Main\Web\Json;
use Bitrix\Main\Web\Uri;
use Bitrix\Rest\AppTable;
use Bitrix\Rest\Configuration\Action\Import;
use Bitrix\Rest\Configuration\Helper;
use Bitrix\Rest\Configuration\Setting;
use Bitrix\Rest\Configuration\Structure;
use Bitrix\Rest\Marketplace;
use Bitrix\Rest\Configuration\DataProvider;

class MarketAppInstaller
{
	public function __construct(private readonly MarketDefaultAppService $marketDefaultAppService)
	{
	}

	/**
	 * Installs marketplace applications from configuration
	 * Reads apps list from .settings.php and installs them in background
	 *
	 * @return void
	 */
	public function installApps(): void
	{
		if (!Loader::includeModule('rest'))
		{
			return;
		}

		$appsToInstall = $this->marketDefaultAppService->getAppsToInstall();

		if (empty($appsToInstall))
		{
			return;
		}

		foreach ($appsToInstall as $app)
		{
			$this->installApplication($app);
		}
	}

	private function installApplication(array $app): Result
	{
		$result = new Result();

		if ($this->isAppInstalled($app['code']))
		{
			return $result;
		}

		$adminId = $this->getAdminId();
		if ($adminId === 0)
		{
			$result->addError(new Error('Administrator user not found'));

			return $result;
		}

		Marketplace\Application::setContextUserId($adminId);
		$installResult = Marketplace\Application::install(
			code: $app['code'],
			version: $app['version'],
			checkHash: $app['checkHash'],
			installHash: $app['installHash'],
		);

		if (isset($installResult['errorDescription']))
		{
			$result->addError(new Error($installResult['errorDescription']));

			return $result;
		}

		return $this->importConfiguration($installResult['id']);
	}

	private function isAppInstalled(string $code): bool
	{
		$app = AppTable::getByClientId($code);

		if (!isset($app['ID']))
		{
			return false;
		}

		return AppTable::isInstalled($app['ID']);
	}

	private function importConfiguration(int $appId): Result
	{
		$result = new Result();

		$app = AppTable::getRowById($appId);
		$prepareArchiveResult = $this->prepareArchive($app);
		if (!$prepareArchiveResult->isSuccess())
		{
			$result->addErrors($prepareArchiveResult->getErrors());
		}

		$import = $this->prepareImport($app);
		$prepareContentResult = $this->prepareContent($app);
		if (!$prepareContentResult->isSuccess())
		{
			$result->addErrors($prepareContentResult->getErrors());
		}

		$content = $prepareContentResult->getData()['content'];
		if (!$content)
		{
			$result->addError(new Error("importConfiguration: Content is empty. {$app['CODE']}"));

			return $result;
		}

		$step = 0;
		$type = AppConfiguration::ENTITY_MCP_SERVER;
		$import->doLoad(
			$step,
			$type,
			$content
		);
		$importErrorList = $import->getNotificationInstance()?->list();
		foreach ($importErrorList as $error)
		{
			if (
				($error['type'] ?? null) === 'exception'
				&& ($error['message'] ?? '') !== ''
			)
			{
				$result->addError(new Error($error['message']));
			}
		}
		$import->doFinish();

		return $result;
	}

	private function getContext(string $appCode): string
	{
		$postfix = 'import' . $appCode;

		return Helper::getInstance()->getContextUser($postfix);
	}

	private function prepareImport(array $app): Import
	{
		$context = $this->getContext($app['CODE']);

		$import = new Import();
		$import->setContext($context);
		$import->setManifestCode(AppConfiguration::MANIFEST_CODE_MCP_SERVER);
		$import->doStart($app);

		$import->getSetting()->set(
			Setting::SETTING_USER_ID,
			$this->getAdminId(),
		);

		return $import;
	}

	private function prepareArchive(array $app): Result
	{
		$result = new Result();

		try
		{
			$fileInfo = \CFile::makeFileArray(Uri::urnEncode($app['URL']));
		}
		catch (FileOpenException $e)
		{
			$result->addError(new Error("prepareArchive: file at {$app['URL']} cannot be opened: " . $e->getMessage()));
		}

		if (empty($fileInfo['tmp_name']))
		{
			$result->addError(new Error("prepareArchive: tmp_name of file at {$app['URL']} is not specified."));

			return $result;
		}

		$checkResult = \CFile::checkFile(
			arFile: $fileInfo,
			mimeType: [
				'application/gzip',
				'application/x-gzip',
				'application/zip',
				'application/x-zip-compressed',
				'application/x-tar'
			],
		);
		if ($checkResult !== '')
		{
			$result->addError(new Error($checkResult));

			return $result;
		}

		$context = $this->getContext($app['CODE']);
		$setting = new Setting($context);
		$setting->deleteFull();

		$structure = new Structure($context);
		if ($structure->unpack($fileInfo))
		{
			$data = [];
			$data['IMPORT_CONTEXT'] = $context;
			$data['APP'] = $app;
			$data['IMPORT_FOLDER_FILES'] = $structure->getFolder();
			$data['IMPORT_ACCESS'] = true;
			$result->setData($data);
		}
		else
		{
			$fileInfoToLog = Json::encode($fileInfo);
			$result->addError(new Error("prepareArchive: Unpacking file $fileInfoToLog failed."));

			return $result;
		}

		return $result;
	}

	private function prepareContent(array $app): Result
	{
		$result = new Result();

		$step = 0;
		$context = $this->getContext($app['CODE']);
		$type = AppConfiguration::ENTITY_MCP_SERVER;
		$structure = new Structure($context);
		$folder = $structure->getFolder() . $type;
		if (!Directory::isDirectoryExists($folder))
		{
			$result->addError(new Error("prepareContent: Folder $folder was not found."));

			return $result;
		}

		$fileList = array_values(array_diff(scandir($folder), ['.', '..']));
		$count = count($fileList);
		if (!isset($fileList[$step]))
		{
			$result->addError(new Error("prepareContent: Folder $folder is empty."));

			return $result;
		}

		$providerCode = DataProvider\Controller::CODE_IO;
		$path = $folder . '/' . $fileList[$step];

		/** @var DataProvider\ProviderBase $disk */
		$provider = DataProvider\Controller::getInstance()->get(
			$providerCode,
			[
				'CONTEXT' => 'app' . $app['ID'],
				'CONTEXT_USER' => $context,
			]
		);

		if (!$provider)
		{
			$result->addError(new Error("prepareContent: Provider with CODE = $providerCode, CONTEXT = app{$app['ID']} and CONTEXT_USER = $context was not found."));

			return $result;
		}

		$content = $provider->getContent($path, $step);
		if ($content['ERROR_CODE'])
		{
			$result->addError(new Error("prepareContent: \Bitrix\Rest\Configuration\DataProvider\ProviderBase::getContent caught {$content['ERROR_CODE']} exception."));

			return $result;
		}

		if ($content['COUNT'] === 0)
		{
			$content['COUNT'] = $count;
		}

		$result->setData(['content' => $content]);

		return $result;
	}

	/**
	 * Returns the ID of the first active administrator user (group ID 1)
	 *
	 * @return int Administrator ID or 0 if not found
	 */
	private function getAdminId(): int
	{
		$user = UserTable::getList([
			'select' => ['ID'],
			'filter' => [
				'=GROUPS.GROUP_ID' => 1,
				'=ACTIVE' => 'Y',
			],
			'limit' => 1,
			'order' => ['ID' => 'ASC'],
			'cache' => ['ttl' => 3600],
		]);

		return (int)$user->fetchObject()?->getId();
	}
}
