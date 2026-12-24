<?php

namespace Bitrix\BIConnector\ExternalSource\Dataset;

use Bitrix\BIConnector\ExternalSource;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Table\TableAccessChecker;
use Bitrix\BIConnector\Access\Service\SourceAccessService;
use Bitrix\BIConnector\ExternalSource\Access\SourceAccessGuard;
use Bitrix\Main\Type\DateTime;

final class DatasetAddPreparation
{
	private const DATASET_NAME_MAX_LENGTH = 30;
	private TableAccessChecker $checker;

	public function prepare(
		int $userId, string $type, array $fields, ?int $sourceId, array $tableGroupIds, array $file,
		?\Closure $prepareFields = null,
	): Result
	{
		$result = new Result();
		$this->checker = new TableAccessChecker($userId);
		$groupIds = self::normalizeTableGroupIds($tableGroupIds);
		$groupResult = $this->checkTableGroupsForAdd($groupIds);
		if (!$groupResult->isSuccess())
		{
			return $groupResult;
		}

		if (!$sourceId)
		{
			$sourceId = (int)($fields['connectionSettings']['connectionId'] ?? 0);
		}
		$isCsv = ExternalSource\Type::tryFrom($type) === ExternalSource\Type::Csv;
		$accessError = !$isCsv && $sourceId > 0
			? SourceAccessGuard::checkUse($sourceId, $userId)
			: SourceAccessGuard::checkAdd($userId);
		if ($accessError)
		{
			return $result->addError($accessError);
		}

		if (ExternalSource\Type::tryFrom($type) === ExternalSource\Type::Csv)
		{
			// a CSV dataset belongs to no connection: a connection named in the request is not bound to it
			$sourceId = null;
			unset($fields['connectionSettings']);
		}
		elseif ($sourceId > 0 && !SourceAccessService::getInstance()->sourceExists($sourceId))
		{
			$result->addError(new UserFacingError(
				Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_SOURCE_NOT_FOUND') ?? '',
				'SOURCE_NOT_FOUND',
			));

			return $result;
		}

		$enumType = ExternalSource\Type::tryFrom($type);
		if (!$enumType)
		{
			$result->addError(new UserFacingError(
				Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_UNKNOWN_DATASET_TYPE_MSGVER_1'),
				'UNKNOWN_TYPE',
			));

			return $result;
		}

		$prepareResult = $prepareFields !== null
			? $prepareFields($fields)
			: (new DatasetFieldsPreparation())->prepare($fields, $file);
		if (!$prepareResult->isSuccess())
		{
			$result->addErrors($prepareResult->getErrors());

			return $result;
		}

		$preparedFields = $prepareResult->getData();

		$file = $preparedFields['file'];
		$dataset = $preparedFields['dataset'];
		$datasetFields = $preparedFields['fields'];
		$datasetSettings = $preparedFields['settings'];

		if ($file)
		{
			$checkFileResult = (new DatasetFileValidator())->validate($enumType, $file);
			if (!$checkFileResult->isSuccess())
			{
				$result->addErrors($checkFileResult->getErrors());

				return $result;
			}
		}

		if (empty($dataset['NAME']))
		{
			$dataset['NAME'] = $this->getDefaultDatasetName($enumType);
		}

		if (mb_strlen($dataset['NAME']) > self::DATASET_NAME_MAX_LENGTH)
		{
			$result->addError(
				new UserFacingError(
					Loc::getMessage(
						'BICONNECTOR_EXTERNAL_SOURCE_DATASET_NAME_LONG_ERROR',
						['#MAX_LENGTH#' => self::DATASET_NAME_MAX_LENGTH],
					) ?? '',
					'NAME_LENGTH',
				),
			);
		}
		elseif (in_array($dataset['NAME'], ExternalSource\SupersetServiceIntegration::getTableList(), true))
		{
			$result->addError(
				new UserFacingError(
					Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_ALREADY_EXIST_ERROR_MSGVER_1') ?? '',
				),
			);
		}

		$dataset['TYPE'] = $enumType->value;
		$dataset['DATE_CREATE'] = new DateTime();
		$dataset['CREATED_BY_ID'] = $userId;

		if (empty($datasetFields))
		{
			$result->addError(new UserFacingError(
				Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_EMPTY_FIELDS'), 'EMPTY_FIELDS',
			));
		}

		if (empty($datasetSettings))
		{
			$result->addError(new UserFacingError(
				Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_EMPTY_SETTINGS'), 'EMPTY_SETTINGS',
			));
		}

		if (!$result->isSuccess())
		{
			return $result->setData([
				'file' => $file, 'dataset' => $dataset, 'fields' => $datasetFields, 'settings' => $datasetSettings,
			]);
		}

		if (
			$this->checker->isRestricted()
			&& !$this->checker->canTakeTableCode((string)$dataset['NAME'])
		)
		{
			$result->addError(new UserFacingError(
				Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_TABLE_ACCESS_ERROR') ?? '',
				'TABLE_ACCESS_DENIED',
			));

			return $result;
		}

		return $result->setData([
			'file' => $file, 'dataset' => $dataset, 'fields' => $datasetFields, 'settings' => $datasetSettings,
			'sourceId' => $sourceId, 'groupIds' => $groupIds,
		]);
	}

	/**
	 * Checks the table groups of a new dataset the same way the dataset form does, before anything is read or created.
	 */
	public static function checkTableGroups(int $userId, array $tableGroupIds): Result
	{
		$preparation = new self();
		$preparation->checker = new TableAccessChecker($userId);

		return $preparation->checkTableGroupsForAdd(self::normalizeTableGroupIds($tableGroupIds));
	}

	private static function normalizeTableGroupIds(array $tableGroupIds): array
	{
		$groupIds = [];
		foreach ($tableGroupIds as $groupId)
		{
			$groupId = is_scalar($groupId)
				? filter_var($groupId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
				: false;
			if ($groupId !== false)
			{
				$groupIds[$groupId] = $groupId;
			}
		}

		return array_values($groupIds);
	}

	private function checkTableGroupsForAdd(array $groupIds): Result
	{
		$result = new Result();
		if (empty($groupIds))
		{
			$result->addError(
				new UserFacingError(
					Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_TABLE_GROUPS_REQUIRED_ERROR') ?? '',
					'TABLE_GROUP_REQUIRED',
				),
			);

			return $result;
		}

		$checker = $this->checker;
		// Under the axis a group that does not exist is refused as one without the right, so its existence
		// is not told to the user who sees it not.
		if (!$checker->isRestricted() && !$checker->doGroupsExist($groupIds))
		{
			$result->addError(
				new UserFacingError(
					Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_TABLE_GROUPS_NOT_FOUND_ERROR') ?? '',
					'TABLE_GROUP_NOT_FOUND',
				),
			);

			return $result;
		}

		if (!$checker->canUseEveryGroup(ActionDictionary::ACTION_BIC_TABLE_EDIT, $groupIds))
		{
			$result->addError(
				new UserFacingError(
					Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_TABLE_GROUPS_ACCESS_ERROR') ?? '',
					'TABLE_ACCESS_DENIED',
				),
			);

			return $result;
		}

		return $result;
	}

	private function getDefaultDatasetName(ExternalSource\Type $type): string
	{
		if ($type === ExternalSource\Type::Csv)
		{
			$code = $type->value . '_table';
		}
		else
		{
			$code = "external_{$type->value}_table";
		}

		$dataset = ExternalSource\Internal\ExternalDatasetTable::getRow([
			'select' => ['NAME'],
			'filter' => ['%=NAME' => $code . '%'],
			'order' => ['ID' => 'DESC'],
		]);
		if ($dataset)
		{
			$currentCode = $dataset['NAME'];
			preg_match_all('/\d+$/', $currentCode, $matches);
			$number = (int)($matches[0][0] ?? 0) + 1;
			$code .= "_$number";
		}

		return $code;
	}
}
