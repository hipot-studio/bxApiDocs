<?php

namespace Bitrix\BIConnector\Controller\ExternalSource;

use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BIConnector\ExternalSource\Viewer;
use Bitrix\BIConnector\ExternalSource\FieldType;
use Bitrix\BIConnector\ExternalSource\TypeConverter;
use Bitrix\BIConnector\Configuration\DataTimezone;
use Bitrix\Main\Type\Date;

final class DatasetViewer
{
	private Type $type;
	private ?int $sourceId = null;
	private ?array $externalTableData = null;
	private ?array $file = null;
	private array $fields;
	private array $settings;
	private ?\DateTimeZone $datasetTimezone = null;
	private \DateTimeZone $configTimezone;
	private bool $restDiagnosticsMode = false;

	public function __construct(Type $type, array $fields, array $settings, private readonly ?\Closure $sourceFactory = null)
	{
		$this->type = $type;
		$this->fields = $fields;
		$this->settings = $settings;

		$this->initTimeZones();
	}

	private function isCsv(): bool
	{
		return $this->type === Type::Csv;
	}

	private function isRest(): bool
	{
		return $this->type === Type::Rest;
	}

	private function isSource1C(): bool
	{
		return $this->type === Type::Source1C;
	}

	private function isExternal(): bool
	{
		return $this->isRest() || $this->isSource1C();
	}

	public function setSourceId(?int $id): self
	{
		$this->sourceId = $id;

		return $this;
	}

	public function setExternalTableData(?array $data): self
	{
		$this->externalTableData = $data;

		return $this;
	}

	public function setFile(array $file): self
	{
		$this->file = $file;

		return $this;
	}

	/**
	 * Lets a REST source name the reason of its failure instead of showing an empty preview.
	 */
	public function setRestDiagnosticsMode(bool $isEnabled): self
	{
		$this->restDiagnosticsMode = $isEnabled;

		return $this;
	}

	public function getData(bool $skipCache = false): array
	{
		$result = [];

		$viewer = $this->getViewer();

		$names = $viewer->getNames();
		$externalCodes = $viewer->getExternalCodes();
		$types = $viewer->getTypes();
		$data = $viewer->getData();

		$needUseDefaultType = $this->needUseDefaultType($data);

		for ($i = 0, $iMax = count($names); $i < $iMax; $i++)
		{
			if ($needUseDefaultType)
			{
				$type = $types[$i];
			}
			else
			{
				$type = FieldType::from($this->fields[$i]['TYPE']);
			}

			$headerData = [
				'name' => $this->prepareCode($names[$i]),
				'externalCode' => $externalCodes[$i],
				'type' => $type,
				'visible' => $this->fields[$i]['VISIBLE'] ?? true,
				'description' => $this->fields[$i]['DESCRIPTION'] ?? '',
			];

			$result['headers'][] = $headerData;
		}

		$result['data'] = $this->convertData($data, $types);

		return $result;
	}

	public function getDataForView(): array
	{
		$data = $this->getData();

		if ($this->needFilterData())
		{
			return $this->filterDataByFields($data);
		}

		return $data;
	}

	public function getDataForSync(): array
	{
		$data = $this->getData();

		if ($this->needMergeData())
		{
			return $this->mergeDataWithFields($data);
		}

		return $data;
	}

	private function needFilterData(): bool
	{
		return $this->fields && $this->file === null;
	}

	private function filterDataByFields(array $data): array
	{
		$result = [
			'headers' => [],
			'data' => [],
		];

		$externalCodes = array_column($data['headers'], 'externalCode');
		$data['data'] = array_map(
			static function ($row) use ($externalCodes) {
				return array_combine($externalCodes, $row);
			},
			$data['data']
		);

		foreach ($this->fields as $field)
		{
			$header = [
				'name' => $field['NAME'],
				'externalCode' => $field['EXTERNAL_CODE'],
				'type' => FieldType::from($field['TYPE']),
				'visible' => $field['VISIBLE'],
				'description' => $field['DESCRIPTION'] ?? '',
			];

			if (isset($field['ID']) && (int)$field['ID'] > 0)
			{
				$header['id'] = (int)$field['ID'];
			}

			$result['headers'][] = $header;
		}

		$existingExternalCodes = array_column($this->fields, 'EXTERNAL_CODE');
		foreach ($data['data'] as $row)
		{
			$tmp = [];

			foreach ($existingExternalCodes as $externalCode)
			{
				if (isset($row[$externalCode]))
				{
					$tmp[] = $row[$externalCode];
				}
				else
				{
					$tmp[] = '';
				}
			}

			$result['data'][] = $tmp;
		}

		return $result;
	}

	private function needMergeData(): bool
	{
		return $this->fields && $this->file === null;
	}

	private function mergeDataWithFields(array $data): array
	{
		$result = [
			'headers' => [],
			'data' => [],
		];

		$externalCodes = array_column($data['headers'], 'externalCode');
		$data['headers'] = array_combine($externalCodes, $data['headers']);
		$data['data'] = array_map(
			static function (array $row) use ($externalCodes) {
				return array_combine($externalCodes, $row);
			},
			$data['data']
		);

		$fields = array_combine(array_column($this->fields, 'EXTERNAL_CODE'), $this->fields);

		$newFields = [];
		foreach ($data['headers'] as $externalCode => $header)
		{
			$field = $fields[$externalCode] ?? null;
			if ($field)
			{
				$tmp = [
					'name' => $field['NAME'],
					'externalCode' => $field['EXTERNAL_CODE'],
					'type' => FieldType::from($field['TYPE']),
					'visible' => $field['VISIBLE'],
					'description' => $field['DESCRIPTION'] ?? '',
				];

				if (isset($field['ID']) && (int)$field['ID'] > 0)
				{
					$tmp['id'] = (int)$field['ID'];
				}

				$result['headers'][$externalCode] = $tmp;
			}
			else
			{
				$newFields[$externalCode] = $header;
			}
		}

		$currentExternalCodes = array_flip(array_column($this->fields, 'EXTERNAL_CODE'));

		if ($newFields)
		{
			$result['headers'] = array_merge($result['headers'], $newFields);

			$newExternalCodes = array_flip(array_column($newFields, 'externalCode'));
			$currentExternalCodes = array_merge($currentExternalCodes, $newExternalCodes);
		}

		$currentExternalCodes = array_filter($currentExternalCodes, function ($code) use ($result) {
			return array_key_exists($code, $result['headers']);
		}, ARRAY_FILTER_USE_KEY );
		$result['headers'] = array_values(array_merge($currentExternalCodes, $result['headers']));

		$result['data'] = array_map(
			static function (array $row) use ($currentExternalCodes) {
				return array_merge($currentExternalCodes, $row);
			},
			$data['data']
		);
		$result['data'] = array_map('array_values', $result['data']);

		return $result;
	}

	private function getViewer(): Viewer\Viewer
	{
		$viewerBuilder = new Viewer\ViewerBuilder($this->sourceFactory);
		$viewerBuilder
			->setType($this->type)
			->setRestDiagnosticsMode($this->restDiagnosticsMode)
		;

		if ($this->file)
		{
			$viewerBuilder->setFile($this->file);
		}

		if ($this->sourceId && $this->externalTableData)
		{
			$viewerBuilder
				->setSourceId($this->sourceId)
				->setExternalTableData($this->externalTableData)
				->setSettings($this->settings)
			;
		}

		return $viewerBuilder->build();
	}

	private function convertData(array $data, array $types): array
	{
		$needUseDefaultType = $this->needUseDefaultType($data);

		$formats = [];
		foreach ($this->settings as $setting)
		{
			$formats[$setting['TYPE']] = $setting['FORMAT'];
		}

		foreach ($data as $rowIndex => $rowValue)
		{
			foreach ($rowValue as $columnIndex => $columnValue)
			{
				$type = $needUseDefaultType
					? $types[$columnIndex]
					: FieldType::from($this->fields[$columnIndex]['TYPE']);
				switch ($type)
				{
					case FieldType::Int:
						// A value the type cannot represent stays visible as is: conversion would
						// turn it into 0 and hide what has to be fixed. Same for the types below.
						$data[$rowIndex][$columnIndex] = TypeConverter::isIntValue($columnValue)
							? TypeConverter::convertToInt($columnValue)
							: TypeConverter::convertToString($columnValue)
						;

						break;

					case FieldType::Double:
						$delimiter = $formats[FieldType::Double->value];
						$data[$rowIndex][$columnIndex] = TypeConverter::isDoubleValue($columnValue, $delimiter)
							? TypeConverter::convertToDouble($columnValue, delimiter: $delimiter)
							: TypeConverter::convertToString($columnValue)
						;

						break;

					case FieldType::Date:
						$format = $formats[FieldType::Date->value];
						if ($columnValue instanceof Date)
						{
							$data[$rowIndex][$columnIndex] = $columnValue->format('Y-m-d');
						}
						else
						{
							$value = TypeConverter::convertToDate($columnValue, $format);
							// A value that does not match the format stays visible as is:
							// the cell is reported as invalid anyway, and an empty one hides what to fix.
							$data[$rowIndex][$columnIndex] = $value
								? $value->format('Y-m-d')
								: TypeConverter::convertToString($columnValue)
							;
						}

						break;

					case FieldType::DateTime:
						$format = $formats[FieldType::DateTime->value];

						if ($columnValue instanceof Date)
						{
							$value = $columnValue;
						}
						elseif ($this->isNeedApplyTimezoneOffset())
						{
							$value = TypeConverter::convertToDateTime($columnValue, $format, $this->datasetTimezone);
						}
						else
						{
							$value = TypeConverter::convertToDateTime($columnValue, $format);
						}

						if ($value)
						{
							if ($this->isNeedApplyTimezoneOffset())
							{
								$value->setTimeZone($this->configTimezone);
							}

							$data[$rowIndex][$columnIndex] = $value->format('Y-m-d H:i:s');
						}
						else
						{
							$data[$rowIndex][$columnIndex] = TypeConverter::convertToString($columnValue);
						}

						break;

					case FieldType::Money:
						$delimiter = $formats[FieldType::Money->value];
						$data[$rowIndex][$columnIndex] = TypeConverter::isMoneyValue($columnValue, $delimiter)
							? self::formatMoney(TypeConverter::convertToMoney($columnValue, delimiter: $delimiter))
							: TypeConverter::convertToString($columnValue)
						;

						break;

					case FieldType::String:
					default:
						$data[$rowIndex][$columnIndex] = TypeConverter::convertToString($columnValue);

						break;
				}
			}
		}

		return $data;
	}

	private function needUseDefaultType(array $data): bool
	{
		if (empty($data))
		{
			return true;
		}

		if (count($data[0]) !== count($this->fields))
		{
			return true;
		}

		if ($this->isExternal())
		{
			return true;
		}

		return false;
	}

	private static function formatMoney(float $value): string
	{
		return number_format($value, 2, '.', '');
	}

	private function prepareCode(string $name): string
	{
		if ($this->isRest())
		{
			return $name;
		}

		$transliteratedName = \CUtil::translit($name, LANGUAGE_ID, ['change_case' => 'U']);
		if ($transliteratedName === '_')
		{
			$transliteratedName = '';
		}

		return $transliteratedName;
	}

	private function initTimeZones(): void
	{
		$timezone = array_filter($this->settings, static function ($setting) {
			return $setting['TYPE'] === FieldType::Timezone->value && !empty($setting['FORMAT']);
		});

		if ($timezone)
		{
			try
			{
				$this->datasetTimezone = new \DateTimeZone(current($timezone)['FORMAT']);
			}
			catch (\Exception)
			{
			}
		}

		if ($this->datasetTimezone === null)
		{
			$this->datasetTimezone = DataTimezone::getDefaultTimezone();
		}

		$this->configTimezone = DataTimezone::getConfigTimezone();
	}

	private function isNeedApplyTimezoneOffset(): bool
	{
		return $this->isCsv();
	}
}
