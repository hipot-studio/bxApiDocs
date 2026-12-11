<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Controller\Location;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\Location\Import\ImportBootstrapProvider;
use Bitrix\Crm\V2\Internal\Service\Location\Import\ImportFileValidator;
use Bitrix\Crm\V2\Internal\Service\Location\Import\ImportProcessAdapter;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sale\Location\Admin\LocationHelper;
use Bitrix\Sale\Location\Import\ImportProcess;

Loc::loadMessages(__FILE__);

final class Import extends Controller
{
	public function configureActions(): array
	{
		$filters = [
			'+prefilters' => [new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST])],
		];

		return [
			'uploadFile' => $filters,
			'step' => $filters,
			'statistics' => $filters,
		];
	}

	public function uploadFileAction(): ?array
	{
		if (!$this->checkAccess())
		{
			return null;
		}

		$file = $_FILES['IMPORT_FILE'] ?? null;
		if (!is_array($file) || !isset($file['error']) || is_array($file['error']))
		{
			return $this->fail('CRM_LOCATION_IMPORT_FILE_REQUIRED', 'FILE_REQUIRED');
		}
		if ((int)$file['error'] !== UPLOAD_ERR_OK)
		{
			if (in_array((int)$file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true))
			{
				return $this->fail('CRM_LOCATION_IMPORT_FILE_TOO_LARGE', 'FILE_TOO_LARGE');
			}
			if ((int)$file['error'] === UPLOAD_ERR_NO_FILE)
			{
				return $this->fail('CRM_LOCATION_IMPORT_FILE_REQUIRED', 'FILE_REQUIRED');
			}
			if ((int)$file['error'] === UPLOAD_ERR_PARTIAL)
			{
				return $this->fail('CRM_LOCATION_IMPORT_FILE_PARTIAL', 'FILE_PARTIAL');
			}
			return $this->fail('CRM_LOCATION_IMPORT_FILE_UPLOAD_FAILED', 'FILE_UPLOAD_FAILED');
		}
		if (
			!isset($file['size'], $file['tmp_name'], $file['type'])
			|| !is_numeric($file['size'])
			|| (int)$file['size'] <= 0
			|| !is_string($file['tmp_name'])
			|| !is_file($file['tmp_name'])
		)
		{
			return $this->fail('CRM_LOCATION_IMPORT_FILE_INVALID', 'FILE_INVALID');
		}
		if ($this->isOverUploadLimit((int)$file['size']))
		{
			return $this->fail('CRM_LOCATION_IMPORT_FILE_TOO_LARGE', 'FILE_TOO_LARGE');
		}

		try
		{
			if (!(new ImportFileValidator())->isValid($file['tmp_name']))
			{
				return $this->fail('CRM_LOCATION_IMPORT_FILE_INVALID', 'FILE_INVALID');
			}

			(new ImportProcessAdapter())->uploadFile();
		}
		catch (\Throwable $exception)
		{
			return $this->fail('CRM_LOCATION_IMPORT_FILE_UPLOAD_FAILED', 'FILE_UPLOAD_FAILED');
		}

		return ['uploaded' => true];
	}

	public function stepAction(): ?array
	{
		if (!$this->checkAccess())
		{
			return null;
		}

		$input = $this->getRequest()->getPostList()->toArray();
		$adapter = new ImportProcessAdapter();
		try
		{
			[$request, $onlyDeleteAll, $firstStep] = $this->normalizeStep($input);
			return $adapter->step($request, $onlyDeleteAll, $firstStep);
		}
		catch (\InvalidArgumentException $exception)
		{
			return $this->fail('CRM_LOCATION_IMPORT_INVALID_PARAMETERS', 'INVALID_PARAMETERS');
		}
		catch (\Throwable $exception)
		{
			$this->addError(new Error(
				Loc::getMessage('CRM_LOCATION_IMPORT_STEP_FAILED') ?? 'Location import failed.',
				'STEP_FAILED',
				['executedStage' => $adapter->getExecutedStage()],
			));
			return null;
		}
	}

	public function statisticsAction(): ?array
	{
		if (!$this->checkAccess())
		{
			return null;
		}

		try
		{
			return (new ImportProcessAdapter())->statistics();
		}
		catch (\Throwable $exception)
		{
			return $this->fail('CRM_LOCATION_IMPORT_STATISTICS_FAILED', 'STATISTICS_FAILED');
		}
	}

	private function checkAccess(): bool
	{
		if (!Loader::includeModule('sale'))
		{
			$this->fail('CRM_LOCATION_IMPORT_SALE_MODULE_MISSING', 'SALE_MODULE_MISSING');
			return false;
		}
		if (!Container::getInstance()->getUserPermissions()->isCrmAdmin())
		{
			$this->fail('CRM_LOCATION_IMPORT_PERMISSION_DENIED', 'ACCESS_DENIED');
			return false;
		}
		if (!LocationHelper::checkLocationEnabled())
		{
			$this->fail('CRM_LOCATION_IMPORT_LOCATION_PRO_UNAVAILABLE', 'LOCATION_PRO_UNAVAILABLE');
			return false;
		}

		return true;
	}

	private function normalizeStep(array $input): array
	{
		$step = $input['step'] ?? null;
		$mode = $input['mode'] ?? null;
		$snapshot = $input['snapshot'] ?? null;
		if (
			!is_numeric($step)
			|| (int)$step < 0
			|| (string)(int)$step !== (string)$step
			|| !in_array($mode, ['import', 'cleanup'], true)
			|| !is_array($snapshot)
		)
		{
			throw new \InvalidArgumentException();
		}
		$onlyDeleteAll = !empty($snapshot['onlyDeleteAll']);
		if (($mode === 'cleanup') !== $onlyDeleteAll)
		{
			throw new \InvalidArgumentException();
		}
		$source = $snapshot['source'] ?? null;
		if (!$onlyDeleteAll && !in_array($source, [ImportProcess::SOURCE_REMOTE, ImportProcess::SOURCE_FILE], true))
		{
			throw new \InvalidArgumentException();
		}

		$timeLimit = $snapshot['timeLimit'] ?? 20;
		if ($timeLimit === '')
		{
			$timeLimit = 20;
		}
		if (!is_numeric($timeLimit) || (int)$timeLimit < 0)
		{
			throw new \InvalidArgumentException();
		}
		$timeLimit = (int)$timeLimit;
		$options = [
			'SOURCE' => $source,
			'TIME_LIMIT' => $timeLimit > 0 ? max(5, $timeLimit) : 0,
			'DROP_ALL' => !empty($snapshot['dropAll']) ? 1 : 0,
			'INTEGRITY_PRESERVE' => !empty($snapshot['integrityPreserve']) ? 1 : 0,
			'EXCLUDE_COUNTRY_DISTRICT' => !empty($snapshot['excludeCountryDistrict']) ? 1 : 0,
			'PACK' => $snapshot['pack'] ?? ImportProcess::PACK_STANDARD,
			'DEPTH_LIMIT' => $snapshot['depthLimit'] ?? '',
		];
		$request = [
			'OPTIONS' => $options,
			'LOCATION_SETS' => [],
			'ADDITIONAL' => [],
		];

		if (!$onlyDeleteAll && $source === ImportProcess::SOURCE_REMOTE)
		{
			$this->validateRemote($snapshot, $request, $options);
		}
		elseif (!$onlyDeleteAll)
		{
			if (!in_array($options['PACK'], [ImportProcess::PACK_STANDARD, ImportProcess::PACK_EXTENDED], true))
			{
				throw new \InvalidArgumentException();
			}
			$options['DEPTH_LIMIT'] = '';
			$fileDirectory = $_SESSION[ImportProcess::USER_FILE_DIRECTORY_SESSION_KEY] ?? null;
			if (!is_string($fileDirectory) || !is_file($fileDirectory . '/' . ImportProcess::USER_FILE_TEMP_NAME))
			{
				throw new \InvalidArgumentException();
			}
		}

		$request['OPTIONS'] = $options;
		return [$request, $onlyDeleteAll, (int)$step === 0];
	}

	private function validateRemote(array $snapshot, array &$request, array &$options): void
	{
		$remote = (new ImportBootstrapProvider())->getRemoteValidationData();
		if (!$remote['canUseRemote'])
		{
			throw new \InvalidArgumentException();
		}
		$sets = $snapshot['locationSets'] ?? [];
		if (!is_array($sets) || $sets === [])
		{
			throw new \InvalidArgumentException();
		}
		$allowedCodes = [];
		$this->collectCodes($remote['locationSets'], $allowedCodes);
		foreach ($sets as $set)
		{
			if (!is_string($set))
			{
				throw new \InvalidArgumentException();
			}
			$code = mb_strtolower(trim((string)$set));
			if (preg_match('/^[a-z0-9]+$/D', $code) !== 1 || !isset($allowedCodes[$code]))
			{
				throw new \InvalidArgumentException();
			}
		}
		$request['LOCATION_SETS'] = array_values(array_unique($sets));
		$depth = $snapshot['depthLimit'] ?? '';
		if ($depth !== '')
		{
			$allowedDepths = array_column($remote['depthLevels'], 'value');
			if (!is_numeric($depth) || !in_array((int)$depth, $allowedDepths, true))
			{
				throw new \InvalidArgumentException();
			}
		}
		$options['DEPTH_LIMIT'] = $depth === '' ? '' : (int)$depth;
		$pack = $options['PACK'] ?? ImportProcess::PACK_STANDARD;
		if (!in_array($pack, [ImportProcess::PACK_STANDARD, ImportProcess::PACK_EXTENDED], true))
		{
			throw new \InvalidArgumentException();
		}
		$options['PACK'] = $pack;
		$additional = $snapshot['additional'] ?? [];
		if (!is_array($additional))
		{
			throw new \InvalidArgumentException();
		}
		$allowedAdditional = array_column($remote['additional'], 'value');
		foreach ($additional as $value)
		{
			if (!in_array($value, $allowedAdditional, true))
			{
				throw new \InvalidArgumentException();
			}
		}
		$request['ADDITIONAL'] = array_values(array_unique($additional));
		if ($options['EXCLUDE_COUNTRY_DISTRICT'] && !$remote['canExcludeCountryDistrict'])
		{
			throw new \InvalidArgumentException();
		}
	}

	private function collectCodes(array $nodes, array &$codes): void
	{
		foreach ($nodes as $node)
		{
			$code = mb_strtolower((string)$node['code']);
			if ($code !== '')
			{
				$codes[$code] = true;
			}
			$this->collectCodes($node['children'] ?? [], $codes);
		}
	}

	private function isOverUploadLimit(int $size): bool
	{
		$setting = trim((string)ini_get('upload_max_filesize'));
		if (preg_match('/^(\d+)([KMG]?)$/iD', $setting, $match) !== 1)
		{
			return false;
		}
		$factor = ['' => 1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824][strtoupper($match[2])];

		return $size > (int)$match[1] * $factor;
	}

	private function fail(string $messageCode, string $errorCode): null
	{
		$this->addError(new Error(Loc::getMessage($messageCode) ?? 'Location import failed.', $errorCode));
		return null;
	}
}
