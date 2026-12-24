<?php

namespace Bitrix\BIConnector\ExternalSource\Dataset;

use Bitrix\BIConnector\ExternalSource;
use Bitrix\BIConnector\Configuration\DataTimezone;
use Bitrix\BIConnector\ExternalSource\FieldType;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class DatasetFieldsPreparation
{
	private static array $datasetMap = [
		'id' => 'ID',
		'name' => 'NAME',
		'verboseName' => 'VERBOSE_NAME',
		'description' => 'DESCRIPTION',
		'externalCode' => 'EXTERNAL_CODE',
		'externalName' => 'EXTERNAL_NAME',
	];

	private static array $fieldsMap = [
		'id' => 'ID',
		'type' => 'TYPE',
		'name' => 'NAME',
		'externalCode' => 'EXTERNAL_CODE',
		'visible' => 'VISIBLE',
		'description' => 'DESCRIPTION',
	];

	public static function getDefaultDataFormats(): array
	{
		return [
			FieldType::Date->value => ExternalSource\Const\Date::Ymd_dash->value,
			FieldType::DateTime->value => ExternalSource\Const\DateTime::Ymd_dash_His_colon->value,
			FieldType::Double->value => ExternalSource\Const\DoubleDelimiter::DOT->value,
			FieldType::Money->value => ExternalSource\Const\MoneyDelimiter::DOT->value,
			FieldType::Timezone->value => DataTimezone::getTimezone(),
		];
	}

	private static function isKnownFieldType(mixed $type): bool
	{
		return is_string($type) && FieldType::tryFrom($type) !== null;
	}

	public function prepare(array $fields, array $file = []): Result
	{
		$result = new Result();
		$datasetProperties = $fields['datasetProperties'] ?? [];
		$datasetFields = $fields['fieldsSettings'] ?? [];
		$datasetSettings = $fields['dataFormats'] ?? [];
		$resultFile = $file;
		$resultDataset = [];
		$resultDatasetFields = [];
		$resultDatasetSettings = [];

		if ($datasetProperties)
		{
			foreach ($datasetProperties as $code => $value)
			{
				if (isset(self::$datasetMap[$code]))
				{
					$resultDataset[self::$datasetMap[$code]] = $value;
				}
			}
		}

		if ($datasetFields)
		{
			foreach ($datasetFields as $field)
			{
				$tmpField = [];
				foreach ($field as $code => $value)
				{
					if (isset(self::$fieldsMap[$code]))
					{
						if ($code === 'visible')
						{
							$value = filter_var($value, FILTER_VALIDATE_BOOLEAN);
						}

						$tmpField[self::$fieldsMap[$code]] = $value;
					}
				}

				if (array_key_exists('TYPE', $tmpField) && !self::isKnownFieldType($tmpField['TYPE']))
				{
					$result->addError(
						new UserFacingError(
							Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_UNKNOWN_FIELD_TYPE'),
							'UNKNOWN_FIELD_TYPE',
						),
					);

					return $result;
				}

				if ($tmpField)
				{
					$resultDatasetFields[] = $tmpField;
				}
			}
		}

		if ($datasetSettings)
		{
			foreach ($datasetSettings as $code => $value)
			{
				$fieldType = FieldType::tryFrom($code);
				if ($fieldType)
				{
					if ($fieldType === FieldType::Timezone && empty($value))
					{
						// Empty timezone means "local server time" and is stored implicitly.
						continue;
					}

					if (empty($value))
					{
						$value = match ($fieldType) {
							FieldType::Date => ExternalSource\Const\Date::Ymd_dash->value,
							FieldType::DateTime => ExternalSource\Const\DateTime::Ymd_dash_His_colon->value,
							FieldType::Double => ExternalSource\Const\DoubleDelimiter::DOT->value,
							FieldType::Money => ExternalSource\Const\MoneyDelimiter::DOT->value,
							// Unknown field type: keep the incoming value instead of failing on a new enum case.
							default => $value,
						};
					}
					elseif (
						$fieldType === FieldType::Date
						|| $fieldType === FieldType::DateTime
					)
					{
						$value = ExternalSource\Const\DateTimeFormatConverter::iso8601ToPhp($value);
					}

					$resultDatasetSettings[] = [
						'TYPE' => $code,
						'FORMAT' => $value,
					];
				}
			}
		}

		$result->setData([
			'file' => $resultFile,
			'dataset' => $resultDataset,
			'fields' => $resultDatasetFields,
			'settings' => $resultDatasetSettings,
		]);

		return $result;
	}
}
