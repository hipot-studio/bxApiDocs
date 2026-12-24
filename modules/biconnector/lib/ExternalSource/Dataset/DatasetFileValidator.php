<?php

namespace Bitrix\BIConnector\ExternalSource\Dataset;

use Bitrix\BIConnector\ExternalSource;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class DatasetFileValidator
{
	public function validate(ExternalSource\Type $type, array $file): Result
	{
		$result = new Result();

		$isFileEmptyResult = $this->checkEmpty($type, $file);
		if (!$isFileEmptyResult->isSuccess())
		{
			$result->addErrors($isFileEmptyResult->getErrors());

			return $result;
		}

		$reader = ExternalSource\FileReader\Factory::getReader($type, $file);

		$row = $reader->getHeaders();
		if (!$row)
		{
			$row = $reader->readAllRowsByOne()->current();
		}

		if (!$row)
		{
			$result->addError(new UserFacingError(
				Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_EMPTY_DATA_ERROR'), 'EMPTY_DATA',
			));

			return $result;
		}

		$rowNumber = 0;
		$valuesCount = count($row);
		foreach ($reader->readAllRowsByOne() as $row)
		{
			$rowNumber++;
			if ($rowNumber > ExternalSource\FileReader\Csv\Settings::MAX_ROWS)
			{
				$result->addError(
					new UserFacingError(
						Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_MAX_ROWS') ?? '',
					),
				);

				break;
			}

			if ($valuesCount !== count($row))
			{
				$result->addError(
					new UserFacingError(
						Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_IMPORT_ERROR') ?? '',
					),
				);

				break;
			}
		}

		if ($result->isSuccess())
		{
			$result->setData(['rowCount' => $rowNumber]);
		}

		return $result;
	}

	public function checkEmpty(ExternalSource\Type $type, array $file): Result
	{
		$result = new Result();

		$reader = ExternalSource\FileReader\Factory::getReader($type, $file);

		$row = $reader->readAllRowsByOne();
		if (!$row->current())
		{
			$result->addError(new UserFacingError(
				Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_EMPTY_DATA_ERROR'), 'EMPTY_DATA',
			));
		}

		return $result;
	}
}
