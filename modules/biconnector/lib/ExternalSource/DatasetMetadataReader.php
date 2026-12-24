<?php

namespace Bitrix\BIConnector\ExternalSource;

use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Table\TableAccessChecker;
use Bitrix\BIConnector\Configuration\DataTimezone;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;

final class DatasetMetadataReader
{
	private const CSV_PREVIEW_ROWS = 20;

	public function read(int $userId, int $datasetId): array
	{
		$dataset = DatasetManager::getById($datasetId);
		if ($dataset === null)
		{
			return ['status' => 'missing'];
		}
		if (!(new TableAccessChecker($userId))->canDo(ActionDictionary::ACTION_BIC_TABLE_VIEW, $dataset->getName()))
		{
			return ['status' => 'not_visible'];
		}
		$fields = $this->internalizeDatasetFields(DatasetManager::getDatasetFieldsById($datasetId));
		$formats = $this->internalizeDatasetSettings(DatasetManager::getDatasetSettingsById($datasetId));
		$source = $dataset->getEnumType() !== Type::Csv ? $dataset->getSource() : null;
		if ($source !== null && !$source->getActive())
		{
			return ['status' => 'inactive_source'];
		}

		return ['status' => 'ready', 'dataset' => $dataset, 'fieldsSettings' => $fields, 'dataFormats' => $formats];
	}

	public function readWithCsvPreview(int $userId, int $datasetId): array
	{
		$metadata = $this->read($userId, $datasetId);
		if ($metadata['status'] !== 'ready' || $metadata['dataset']->getEnumType() !== Type::Csv)
		{
			return $metadata;
		}

		$dataset = $metadata['dataset'];
		$source = new Source\Csv($dataset->getId());
		$data = $source->readFirstNData($dataset->getName(), self::CSV_PREVIEW_ROWS);
		if ($data === null)
		{
			return $metadata + ['previewStatus' => 'unavailable', 'previewRows' => []];
		}
		$names = array_column($metadata['fieldsSettings'], 'name');
		$rows = [];
		foreach ($data as $row)
		{
			$ordered = [];
			foreach ($names as $name)
			{
				if (array_key_exists($name, $row))
				{
					$ordered[$name] = $row[$name];
				}
			}
			$rows[] = $this->preparePreviewRow($ordered, $metadata['fieldsSettings']);
		}

		return $metadata + ['previewStatus' => 'ready', 'previewRows' => $rows];
	}

	private function preparePreviewRow(array $row, array $fieldsSettings): array
	{
		$result = [];
		foreach (array_values($row) as $index => $value)
		{
			if ($value instanceof DateTime)
			{
				$value->setTimeZone(DataTimezone::getConfigTimezone());
				$result[] = $value->format('Y-m-d H:i:s');
			}
			elseif ($value instanceof Date)
			{
				$result[] = $value->format('Y-m-d');
			}
			elseif ($fieldsSettings[$index]['type'] === FieldType::Money->value)
			{
				$result[] = number_format($value, 2, '.', '');
			}
			else
			{
				$result[] = $value;
			}
		}

		return $result;
	}

	private function internalizeDatasetFields(Internal\ExternalDatasetFieldCollection $datasetFields): array
	{
		$result = [];

		foreach ($datasetFields as $field)
		{
			$result[] = [
				'id' => $field->getId() ?? 0,
				'visible' => $field->getVisible() ?? true,
				'type' => $field->getType() ?? '',
				'name' => $field->getName() ?? '',
				'originalName' => $field->getExternalCode() ?? '',
				'externalCode' => $field->getExternalCode() ?? '',
				'description' => $field->getDescription() ?? '',
			];
		}

		return $result;
	}

	private function internalizeDatasetSettings(Internal\ExternalDatasetFieldFormatCollection $datasetSettings): array
	{
		$result = [
			FieldType::Money->value => '',
			FieldType::Date->value => '',
			FieldType::DateTime->value => '',
			FieldType::Double->value => '',
			FieldType::Timezone->value => '',
		];

		foreach ($datasetSettings as $setting)
		{
			$format = $setting->getFormat();
			if (
				(
					$setting->getType() === FieldType::Date->value
					&& Const\Date::tryFrom($format) === null
				)
				||
				(
					$setting->getType() === FieldType::DateTime->value
					&& Const\DateTime::tryFrom($format) === null
					&& $format !== Const\DateTime::ISO_8601
				)
			)
			{
				// Custom formats are passed to the frontend in ISO 8601 notation, predefined ones as is.
				$format = Const\DateTimeFormatConverter::phpToIso8601($format);
			}

			$result[mb_strtolower($setting->getType())] = $format;
		}

		return $result;
	}
}
