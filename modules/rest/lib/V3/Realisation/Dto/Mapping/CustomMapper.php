<?php

namespace Bitrix\Rest\V3\Realisation\Dto\Mapping;

use Bitrix\Main\Error;
use Bitrix\Main\Text\StringHelper;
use Bitrix\Main\UserField\Types\BooleanType;
use Bitrix\Main\Validation\Validator\LengthValidator;
use Bitrix\Main\Validation\Validator\RegExpValidator;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Dto\Mapping\Mapper;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Realisation\Dto\Field\CustomDto;

final class CustomMapper extends Mapper
{
	private const LABEL_FIELDS = [
		'editFormLabel',
		'listColumnLabel',
		'listFilterLabel',
		'errorMessage',
		'helpMessage',
	];

	/** A language id of b_user_field_lang, char(2); \z, unlike $, does not let a trailing line break through */
	private const LABEL_LANGUAGE_PATTERN = '/^[a-z]{2}\z/';

	/** Size of the label columns of b_user_field_lang, varchar(255) */
	private const LABEL_MAX_LENGTH = 255;

	private static array $fieldMapping = [
		'id' => 'ID',
		'entityId' => 'ENTITY_ID',
		'name' => 'FIELD_NAME',
		'userTypeId' => 'USER_TYPE_ID',
		'xmlId' => 'XML_ID',
		'sort' => 'SORT',
		'isMultiple' => 'MULTIPLE',
		'isMandatory' => 'MANDATORY',
		'showFilter' => 'SHOW_FILTER',
		'showInList' => 'SHOW_IN_LIST',
		'editInList' => 'EDIT_IN_LIST',
		'isSearchable' => 'IS_SEARCHABLE',
		'settings' => 'SETTINGS',
		'editFormLabel' => 'EDIT_FORM_LABEL',
		'listColumnLabel' => 'LIST_COLUMN_LABEL',
		'listFilterLabel' => 'LIST_FILTER_LABEL',
		'errorMessage' => 'ERROR_MESSAGE',
		'helpMessage' => 'HELP_MESSAGE',
	];

	public function mapCollection(array $items, array $fields = []): DtoCollection
	{
		$collection = new DtoCollection(CustomDto::class);
		foreach ($items as $item)
		{
			$dto = $this->mapCustomDto($item, $fields);
			$collection->add($dto);
		}

		return $collection;
	}

	private function mapCustomDto(array $itemData, array $fields): CustomDto
	{
		$dto = new CustomDto();
		if (isset($itemData['ID']))
		{
			$dto->id = (int)$itemData['ID']; // id always present
		}

		$emptyFields = empty($fields);

		foreach (self::$fieldMapping as $dtoField => $dataField)
		{
			if ($emptyFields || in_array($dtoField, $fields, true))
			{
				switch ($dtoField)
				{
					case 'isMultiple':
					case 'isMandatory':
					case 'showInList':
					case 'editInList':
					case 'isSearchable':
						$dto->{$dtoField} = $itemData[$dataField] === 'Y';
						break;
					case 'sort':
						$dto->{$dtoField} = (int)$itemData[$dataField];
						break;
					case 'settings':
						$dto->settings = [];
						$isBoolean = ($itemData['USER_TYPE_ID'] ?? null) === BooleanType::USER_TYPE_ID;
						foreach ($itemData[$dataField] as $settingKey => $settingValue)
						{
							if ($isBoolean && $settingKey === 'DEFAULT_VALUE')
							{
								// the way BooleanType::prepareSettings() reads its number
								$settingValue = (int)$settingValue === 1;
							}
							elseif (in_array($settingValue, ['Y', 'N'], true))
							{
								$settingValue = $settingValue === 'Y';
							}
							$dto->settings[StringHelper::snake2camel($settingKey, true)] = $settingValue;
						}
						break;
					case 'xmlId':
						$dto->{$dtoField} = isset($itemData[$dataField]) ? (string)$itemData[$dataField] : null;
						break;
					default:
						$dto->{$dtoField} = $itemData[$dataField];
						break;
				}
			}
		}

		return $dto;
	}

	/**
	 * @throws RequestValidationException when a label cannot be stored by main
	 */
	public function getValuesForAdd(CustomDto $dto, string $language): array
	{
		$items = [];
		foreach (array_keys(self::$fieldMapping) as $dtoField)
		{
			if (isset($dto->{$dtoField}))
			{
				$items[$dtoField] = $dto->{$dtoField};
			}
		}

		$labelErrors = $this->getLabelErrors($items, $language);
		if (!empty($labelErrors))
		{
			throw new RequestValidationException($labelErrors);
		}

		return $this->getValuesForAddFromItems($items, $language);
	}

	/**
	 * The same description of a field to create, built from the raw items of the request instead
	 * of a validated dto. An access check runs before the action converts the request, and it has
	 * to name the field the way the storage names it without turning an invalid body into a
	 * validation error of its own.
	 *
	 * A label given as a string is the label of $language; without a language it stays a string, the
	 * access check reads no labels. Languages of labels are lowercased, the way main stores them.
	 */
	public function getValuesForAddFromItems(array $items, ?string $language = null): array
	{
		$values = [];

		foreach (self::$fieldMapping as $dtoField => $dataField)
		{
			if (!isset($items[$dtoField]))
			{
				continue;
			}

			$value = $items[$dtoField];

			switch ($dtoField)
			{
				case 'isMultiple':
				case 'isMandatory':
				case 'showInList':
				case 'editInList':
				case 'isSearchable':
					$values[$dataField] = $value ? 'Y' : 'N';
					break;

				case 'id':
				case 'sort':
					$values[$dataField] = (int)$value;
					break;

				case 'settings':
					$values[$dataField] = [];
					// a raw item is not typed by the dto yet, so it may be anything the client sent
					if (is_iterable($value))
					{
						foreach ($value as $key => $valueItem)
						{
							$mappedKey = mb_strtoupper(StringHelper::camel2snake((string)$key));
							$values[$dataField][$mappedKey] = $this->mapSettingValue($mappedKey, $valueItem);
						}
					}
					break;

				case 'editFormLabel':
				case 'listColumnLabel':
				case 'listFilterLabel':
				case 'errorMessage':
				case 'helpMessage':
					$values[$dataField] = $this->mapLabel($value, $language);
					break;

				default:
					$values[$dataField] = $value;
					break;
			}
		}

		return $values;
	}

	/**
	 * @throws RequestValidationException when a label cannot be stored by main
	 */
	public function getValuesForUpdate(CustomDto $dto, string $language): array
	{
		$values = $this->getValuesForAdd($dto, $language);
		unset($values['ENTITY_ID'], $values['FIELD_NAME'], $values['USER_TYPE_ID']);

		return $values;
	}

	private function mapLabel(mixed $label, ?string $language): mixed
	{
		if (is_string($label))
		{
			return $language !== null ? [strtolower($language) => $label] : $label;
		}

		if (!is_array($label))
		{
			return $label;
		}

		$labels = [];
		foreach ($label as $labelLanguage => $text)
		{
			$labels[strtolower((string)$labelLanguage)] = $text;
		}

		return $labels;
	}

	/**
	 * main writes the language of a label into the key of b_user_field_lang without checking it, and a longer
	 * language or label fails the query or, cut by MySQL, overwrites another stored label. A label given as
	 * a string is kept under the language of the response, so that language is checked as well. The errors
	 * are addressed to the label, or to its language when the label is given by languages.
	 *
	 * @return Error[]
	 */
	private function getLabelErrors(array $items, string $language): array
	{
		$languageValidator = new RegExpValidator(self::LABEL_LANGUAGE_PATTERN);
		$lengthValidator = new LengthValidator(max: self::LABEL_MAX_LENGTH);

		$errors = [];
		foreach (self::LABEL_FIELDS as $dtoField)
		{
			$label = $items[$dtoField] ?? null;
			if (!is_string($label) && !is_array($label))
			{
				continue;
			}

			$labels = is_string($label) ? [$language => $label] : $label;
			foreach ($labels as $labelLanguage => $text)
			{
				$results = [$languageValidator->validate(strtolower((string)$labelLanguage))];
				if ($text !== null)
				{
					$results[] = $lengthValidator->validate(is_scalar($text) ? (string)$text : $text);
				}

				$address = is_string($label) ? $dtoField : $dtoField . '.' . $labelLanguage;
				foreach ($results as $result)
				{
					foreach ($result->getErrors() as $error)
					{
						$errors[] = $error->setCode($address);
					}
				}
			}
		}

		return $errors;
	}

	/**
	 * The types of main keep flags as Y/N, except the boolean type that keeps its default value as a number.
	 */
	private function mapSettingValue(string $key, mixed $value): mixed
	{
		if (!is_bool($value))
		{
			return $value;
		}

		if ($key === 'DEFAULT_VALUE')
		{
			return (int)$value;
		}

		return $value ? 'Y' : 'N';
	}
}
