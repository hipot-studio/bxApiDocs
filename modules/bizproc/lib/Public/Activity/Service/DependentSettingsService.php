<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Service;

use Bitrix\Bizproc\BaseType\Select;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Entity\Activity\HiddenSetting;
use Bitrix\Bizproc\Internal\Entity\Activity\InvalidValueSetting;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingDeclarations;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingDepends;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingDependsCases;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingHiddenValuePolicy;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingInvalidValuePolicy;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingVisibility;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingVisibilityState;
use Bitrix\Bizproc\Internal\Service\Activity\SettingsDependsEvaluator;
use Bitrix\Bizproc\Internal\Service\Activity\SettingsVisibilityEvaluator;
use Bitrix\Main\Error;

/**
 * Dependencies between the settings of an activity, as the save of a settings form sees them.
 *
 * A setting is hidden only when its `Visibility` is known to be `hidden`: every input is known and none is
 * an expression - in its field or in `<FieldName>_text`, as {@see \CBPActivity::isExpression()} tells it. An input
 * held by an expression leaves `Depends` with the full options of the setting. A hidden setting is cleared on save
 * unless its `Visibility.OnHidden` keeps the value; either way it is not checked against active options. A setting
 * with `Depends` must hold the keys of its active options; a caption of an option is not its key. With `Cases`, the
 * active options are those of the first met case, and empty ones of the met case leave the setting the empty value.
 * A value outside the active options is an error unless `Depends.OnInvalid` clears it or replaces it with the
 * `Default` of the met case - or, without one, of the setting - that the active options hold; an empty value, an
 * expression and a hidden setting are never cleared or replaced. Settings without these declarations are not
 * looked at.
 */
final class DependentSettingsService
{
	/**
	 * @param array $propertiesMap Properties map of the activity, keyed by the property key.
	 * @param array $currentValues Values of the form, keyed by `FieldName`; `<FieldName>_text` holds an expression.
	 */
	public function resolve(array $propertiesMap, array $currentValues): DependentSettingsResult
	{
		$visibilityEvaluator = new SettingsVisibilityEvaluator();
		$dependsEvaluator = new SettingsDependsEvaluator();
		$hidden = [];
		$invalidValues = [];
		$errors = [];

		foreach ($propertiesMap as $key => $property)
		{
			if (!is_array($property))
			{
				continue;
			}

			$declarations = SettingDeclarations::fromProperty($property);
			$visibility = $declarations->visibility;
			$visibilityState = $visibility === null
				? null
				: $visibilityEvaluator->evaluate(
					$visibility,
					$this->readInputs($visibility, $propertiesMap, $currentValues),
				)
			;
			if ($visibilityState === SettingVisibilityState::Hidden)
			{
				$fieldName = $property['FieldName'] ?? null;
				$hidden[$key] = new HiddenSetting(
					is_string($fieldName) && $fieldName !== '' ? $fieldName : null,
					$property['Default'] ?? null,
					$visibility->onHidden,
				);

				continue;
			}

			$depends = $declarations->depends;
			if ($depends !== null && ($property['Type'] ?? null) === FieldType::SELECT)
			{
				$case = $dependsEvaluator->evaluateCase(
					$depends,
					$this->readInputs($depends, $propertiesMap, $currentValues),
				);
				$options = $case?->options;
				if ($options === [] && $depends instanceof SettingDependsCases)
				{
					// Select checks no value against an empty set; the met case leaves the setting the empty value only
					$options = ['' => ''];
				}
				$options ??= $property['Options'] ?? null;
				if (is_array($options) && is_string($property['FieldName'] ?? null))
				{
					$optionErrors = $this->checkOptions($property, $options, $currentValues);
					$invalidValue = $optionErrors
						? $this->markInvalidValue($property, $depends->onInvalid, $case, $options, $currentValues)
						: null
					;
					if ($invalidValue === null)
					{
						array_push($errors, ...$optionErrors);
					}
					else
					{
						$invalidValues[$key] = $invalidValue;
					}
				}
			}
		}

		$result = new DependentSettingsResult($hidden, $invalidValues);
		$result->addErrors($errors);

		return $result;
	}

	/**
	 * A hidden setting reaches the activity with its `Default` or with no value at all: its field, the expression
	 * of the field and the companion fields named after it - the conditions of a filter, the parts of a chosen
	 * item - are dropped. A companion field is the one of the setting with the longest field name it begins with,
	 * so a hidden setting never takes away the fields of another setting whose name merely extends its own.
	 * A hidden setting whose `Visibility.OnHidden` keeps the value reaches the activity with its fields as they came.
	 *
	 * @param array $values Values of the form, keyed by `FieldName`.
	 */
	public function withoutHiddenSettings(array $propertiesMap, DependentSettingsResult $result, array $values): array
	{
		$fieldNames = $this->collectFieldNames($propertiesMap);
		foreach ($result->getHiddenSettings() as $setting)
		{
			$fieldName = $setting->fieldName;
			if ($fieldName === null || $setting->onHidden === SettingHiddenValuePolicy::Preserve)
			{
				continue;
			}

			$values = $this->withoutSettingFields($values, $fieldName, $fieldNames);
			if ($setting->default !== null)
			{
				$values[$fieldName] = $setting->default;
			}
		}

		return $values;
	}

	/**
	 * A setting whose `Depends.OnInvalid` clears its value reaches the activity with no value at all, one that
	 * replaces it - with the `Default` the result holds; either way its expression and companion fields are dropped
	 * by the rule of {@see self::withoutHiddenSettings()}. Other values stay as they came.
	 *
	 * @param array $values Values of the form, keyed by `FieldName`.
	 */
	public function withValuePolicies(array $propertiesMap, DependentSettingsResult $result, array $values): array
	{
		$fieldNames = $this->collectFieldNames($propertiesMap);
		foreach ($result->getInvalidValueSettings() as $setting)
		{
			$values = $this->withoutSettingFields($values, $setting->fieldName, $fieldNames);
			if ($setting->policy === SettingInvalidValuePolicy::Default)
			{
				$values[$setting->fieldName] = $setting->value;
			}
		}

		return $values;
	}

	/**
	 * @return string[] Field names of the settings, keyed by the property key.
	 */
	private function collectFieldNames(array $propertiesMap): array
	{
		$fieldNames = [];
		foreach ($propertiesMap as $key => $property)
		{
			$fieldName = is_array($property) ? ($property['FieldName'] ?? null) : null;
			if (is_string($fieldName) && $fieldName !== '')
			{
				$fieldNames[$key] = $fieldName;
			}
		}

		return $fieldNames;
	}

	/**
	 * @param string[] $fieldNames Field names of all the settings.
	 */
	private function withoutSettingFields(array $values, string $fieldName, array $fieldNames): array
	{
		foreach (array_keys($values) as $valueKey)
		{
			if (
				is_string($valueKey)
				&& str_starts_with($valueKey, $fieldName . '_')
				&& $this->findOwnerFieldName($valueKey, $fieldNames) === $fieldName
			)
			{
				unset($values[$valueKey]);
			}
		}
		unset($values[$fieldName]);

		return $values;
	}

	/**
	 * @param array $options Active options the value is outside of.
	 */
	private function markInvalidValue(
		array $property,
		SettingInvalidValuePolicy $policy,
		?SettingDepends $case,
		array $options,
		array $currentValues,
	): ?InvalidValueSetting
	{
		$fieldName = $property['FieldName'];
		$value = $currentValues[$fieldName] ?? null;
		if (
			$policy === SettingInvalidValuePolicy::Error
			|| $this->isEmptyValue($value)
			|| $this->holdsExpression($value)
			|| \CBPActivity::isExpression($currentValues[$fieldName . '_text'] ?? null)
		)
		{
			return null;
		}

		if ($policy === SettingInvalidValuePolicy::Clear)
		{
			return new InvalidValueSetting($fieldName, $policy, null);
		}

		$default = $case?->hasDefault ? $case->default : ($property['Default'] ?? null);
		if ($this->isEmptyValue($default) || $this->checkOptions($property, $options, [$fieldName => $default]))
		{
			return null;
		}

		return new InvalidValueSetting($fieldName, $policy, $default);
	}

	private function isEmptyValue(mixed $value): bool
	{
		if (is_array($value))
		{
			foreach ($value as $item)
			{
				if ($item !== null && $item !== '' && $item !== [])
				{
					return false;
				}
			}

			return true;
		}

		return $value === null || $value === '';
	}

	private function holdsExpression(mixed $value): bool
	{
		foreach (is_array($value) ? $value : [$value] as $item)
		{
			if (\CBPActivity::isExpression($item))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string[] $fieldNames
	 */
	private function findOwnerFieldName(string $valueKey, array $fieldNames): ?string
	{
		$owner = null;
		foreach ($fieldNames as $fieldName)
		{
			$isOwned = $valueKey === $fieldName || str_starts_with($valueKey, $fieldName . '_');
			if ($isOwned && ($owner === null || mb_strlen($fieldName) > mb_strlen($owner)))
			{
				$owner = $fieldName;
			}
		}

		return $owner;
	}

	/**
	 * @param array $propertiesMap Properties map of the activity, keyed by the property key.
	 * @param array $currentValues Values of the form, keyed by `FieldName`; `<FieldName>_text` holds an expression.
	 * @return array Values of the inputs, keyed by the keys of `Inputs`.
	 */
	private function readInputs(
		SettingVisibility|SettingDepends|SettingDependsCases $declaration,
		array $propertiesMap,
		array $currentValues,
	): array
	{
		$values = [];
		foreach ($declaration->inputs as $key => $input)
		{
			// the form sends the expression of a field in `<FieldName>_text`; it stands for the value of the input
			// even next to the value the field itself still sends
			$text = $currentValues[$input->fieldName . '_text'] ?? null;
			$value = \CBPActivity::isExpression($text) ? $text : ($currentValues[$input->fieldName] ?? null);
			$value = $this->singleValue($value, $propertiesMap, $input->fieldName);
			$values[$key] = $input->readValue($value);
		}

		return $values;
	}

	/**
	 * A setting holds one value unless its property is `Multiple`: a list that comes for a single setting is written
	 * as its first item. A list is what the save of a single field reads as one - CBPHelper::isAssociativeArray
	 * leaves alone the keys of a form that numbers its items `n1`, `n2`. The list of a multiple setting, an
	 * expression and a value of a setting the map does not hold stay as they came.
	 *
	 * @param array $propertiesMap Properties map of the activity, keyed by the property key.
	 */
	private function singleValue(mixed $value, array $propertiesMap, string $fieldName): mixed
	{
		if (!is_array($value) || !$value || \CBPHelper::isAssociativeArray($value))
		{
			return $value;
		}

		foreach ($propertiesMap as $property)
		{
			$isSameSetting = is_array($property) && ($property['FieldName'] ?? null) === $fieldName;
			if ($isSameSetting && !\CBPHelper::getBool($property['Multiple'] ?? null))
			{
				return array_values($value)[0];
			}
		}

		return $value;
	}

	/**
	 * @return Error[]
	 */
	private function checkOptions(array $property, array $options, array $currentValues): array
	{
		$fieldName = $property['FieldName'];
		// Select takes a caption for the key of its option; captions it cannot match leave it the keys alone
		$keys = [];
		foreach ($options as $key => $caption)
		{
			if (is_array($caption) && count($caption) === 2)
			{
				$keys[$key] = [array_values($caption)[0], []];
			}
			else
			{
				$keys[$key] = [];
			}
		}
		$fieldType = new FieldType(['Options' => $keys] + $property, [], Select::class);
		$fieldErrors = [];
		$fieldType->extractValue(['Field' => $fieldName], $currentValues, $fieldErrors);

		$errors = [];
		foreach ($fieldErrors as $error)
		{
			$errors[] = new Error(
				(string)($error['message'] ?? ''),
				$error['code'] ?? 0,
				['parameter' => $fieldName],
			);
		}

		return $errors;
	}
}
