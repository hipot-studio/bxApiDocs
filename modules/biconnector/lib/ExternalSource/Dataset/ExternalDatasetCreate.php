<?php

namespace Bitrix\BIConnector\ExternalSource\Dataset;

use Bitrix\BIConnector\Access\Service\TableGroupService;
use Bitrix\BIConnector\ExternalSource\DatasetManager;
use Bitrix\BIConnector\Controller\ExternalSource\FileImporter;
use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\Main\Web\Json;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class ExternalDatasetCreate
{
	private const SAFE_SAVE_ERROR_CODES = [
		'DATASET_ALREADY_EXIST',
		'DUPLICATE_FIELDS',
		'NAME_EXISTS',
		'NAME_FORMAT',
		'EXTERNAL_CODE_FORMAT',
	];

	public function create(
		int $actorId, string $type, array $uiFields, ?int $sourceId, array $tableGroupIds,
		?callable $beforeCommit = null,
		array $file = [],
		?\Closure $prepareFields = null,
	): Result
	{
		$prepared = (new DatasetAddPreparation())->prepare($actorId, $type, $uiFields, $sourceId, $tableGroupIds,
			$file, $prepareFields);
		if (!$prepared->isSuccess())
		{
			return $prepared;
		}

		$data = $prepared->getData();
		$result = DatasetManager::add($data['dataset'], $data['fields'], $data['settings'],
			$data['sourceId'], $data['groupIds'], $beforeCommit);
		if (!$result->isSuccess())
		{
			return (new Result())->addErrors(self::addErrors($result));
		}

		$file = $data['file'];
		if ($file)
		{
			$id = (int)$result->getData()['id'];
			try
			{
				$importer = new FileImporter($id, $file);
				$importResult = $importer->import();
				if (!$importResult->isSuccess())
				{
					return (new Result())->addError(new UserFacingError(
						Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_IMPORT_ERROR') ?? '',
						'IMPORT_ERROR',
					));
				}
			}
			catch (\Exception)
			{
				return (new Result())->addError(new UserFacingError(
					Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_IMPORT_ERROR') ?? '',
					'IMPORT_ERROR_EXCEPTION',
				));
			}

			self::saveFileParsingSettings($id, $type, $file);
		}

		return $result;
	}

	public static function saveFileParsingSettings(int $datasetId, string $type, array $file): void
	{
		if ($type !== Type::Csv->value)
		{
			return;
		}

		$saveResult = DatasetManager::saveFileParsingSettings($datasetId, [
			'delimiter' => $file['delimiter'] ?? null,
			'encoding' => $file['encoding'] ?? null,
			'hasHeaders' => $file['hasHeaders'] ?? null,
		]);

		if ($saveResult->isSuccess())
		{
			return;
		}

		// Imported data cannot be rolled back; unsaved settings only make the form use defaults.
		\CEventLog::Add([
			'SEVERITY' => \CEventLog::SEVERITY_WARNING,
			'AUDIT_TYPE_ID' => 'BICONNECTOR_CSV_PARSING_SETTINGS_SAVE_ERROR',
			'MODULE_ID' => 'biconnector',
			'ITEM_ID' => 'external_source',
			'DESCRIPTION' => Json::encode([
				'datasetId' => $datasetId,
				'errors' => $saveResult->getErrorMessages(),
			]),
		]);
	}

	public static function addErrors(Result $result): array
	{
		if ($result->getErrorCollection()->getErrorByCode(TableGroupService::ERROR_TABLE_CODE_RESERVED))
		{
			return [new UserFacingError(
				Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_NAME_RESERVED_ERROR') ?? '',
				'TABLE_NAME_RESERVED',
			)];
		}

		return self::saveErrors($result->getErrors(),
			Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_ADD_ERROR_MSGVER_1') ?? '', 'ADD_ERROR');
	}

	public static function saveErrors(array $errors, string $fallbackMessage, string $fallbackCode): array
	{
		$knownErrors = [];
		$replacedErrors = [];
		foreach ($errors as $error)
		{
			if (in_array($error->getCode(), self::SAFE_SAVE_ERROR_CODES, true))
			{
				$knownErrors[] = new UserFacingError($error->getMessage(), $error->getCode(), $error->getCustomData());
			}
			else
			{
				$replacedErrors[] = $error;
			}
		}

		if (!empty($replacedErrors))
		{
			Logger::logErrors($replacedErrors, ['FALLBACK_CODE' => $fallbackCode]);
		}

		return $knownErrors ?: [new UserFacingError($fallbackMessage, $fallbackCode)];
	}
}
