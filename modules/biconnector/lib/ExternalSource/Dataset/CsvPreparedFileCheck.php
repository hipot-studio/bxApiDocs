<?php

namespace Bitrix\BIConnector\ExternalSource\Dataset;

use Bitrix\BIConnector\ExternalSource\FileReader\Factory;
use Bitrix\BIConnector\ExternalSource\FileReader\Csv\Settings;
use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BIConnector\ExternalSource\Validation\ImportDataValidator;
use Bitrix\BIConnector\ExternalSource\Validation\Rules\RulesProvider;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class CsvPreparedFileCheck
{
	private const MAX_ERRORS_COUNT = 200;

	public function check(array $file, array $datasetFields, array $datasetSettings, ?int $rowsLimit = null): Result
	{
		$checkResult = new Result();
		$reader = Factory::getReader(Type::Csv, $file);
		$rulesMap = RulesProvider::getRules(Type::Csv, $datasetSettings);
		$validator = new ImportDataValidator($rulesMap, $datasetFields);
		$errorsCount = 0;
		$rowsCount = 0;
		$result = [];
		foreach ($reader->readAllRowsByOne() as $fileRowNumber => $row)
		{
			$rowsCount++;
			if ($rowsLimit !== null && $rowsCount > $rowsLimit)
			{
				break;
			}

			if ($rowsCount > Settings::MAX_ROWS)
			{
				$checkResult->addError(
					new UserFacingError(
						Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_MAX_ROWS') ?? '',
					),
				);

				return $checkResult;
			}

			$rowValidationResult = $validator->validateRow($row);
			if (!$rowValidationResult->isSuccess())
			{
				$rowNumber = $file['hasHeaders'] ? $rowsCount + 1 : $rowsCount;
				$result[$rowNumber] = self::addFileRowNumber($rowValidationResult->getErrors(), $fileRowNumber);
				$errorsCount += count($rowValidationResult->getErrors());
				if ($errorsCount > self::MAX_ERRORS_COUNT)
				{
					break;
				}
			}
		}

		return $checkResult->setData(['checkFileErrors' => $result]);
	}

	private static function addFileRowNumber(array $errors, int $fileRowNumber): array
	{
		return array_map(
			static fn(Error $error): Error => new Error(
				$error->getMessage(),
				$error->getCode(),
				[...(array)$error->getCustomData(), 'line' => $fileRowNumber],
			),
			$errors,
		);
	}
}
