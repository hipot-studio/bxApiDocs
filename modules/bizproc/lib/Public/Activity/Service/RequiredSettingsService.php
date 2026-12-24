<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Service;

use Bitrix\Bizproc\Internal\Config\FieldsFrameworkFeature;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingDeclarations;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingRequiredWhen;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingVisibility;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingVisibilityState;
use Bitrix\Bizproc\Internal\Service\Activity\SettingsVisibilityEvaluator;
use Bitrix\Main\Localization\Loc;

/**
 * Whether the settings of an activity are required, as the check of saved values sees them.
 *
 * With the fields framework on, a setting its `Visibility` reliably hides is not required whatever else it declares:
 * the save has already cleared its value. Otherwise a setting with the key `RequiredWhen` is required unless its
 * condition is known to be unmet: a met, unknown or broken declaration requires it, and the static `Required` is not
 * read. A setting without the key keeps its static `Required`. An empty string in an enum input that does not allow it
 * stands for no value, so the input takes its `Default`, as on the save of the settings form. Outside that save
 * no value given for an input that allows the empty string (an enum listing it, an input without `Allowed`) stands
 * for that string, as a select saves its empty option.
 * The check of a settings form save is told the keys the save hid: they are the only hidden settings, `Visibility` is
 * not evaluated again, and the save itself reads the empty option the form sent.
 */
final class RequiredSettingsService
{
	private ?bool $skipHiddenSettings;
	private SettingsVisibilityEvaluator $evaluator;

	/**
	 * @param bool|null $skipHiddenSettings Whether settings hidden by `Visibility` are skipped; null reads the switch
	 * of the fields framework.
	 */
	public function __construct(?bool $skipHiddenSettings = null)
	{
		$this->skipHiddenSettings = $skipHiddenSettings;
		$this->evaluator = new SettingsVisibilityEvaluator();
	}

	/**
	 * @param array $property Property of the activity map.
	 * @param array $values Values of the properties, keyed by the property key; the keys of `Inputs` are those keys.
	 */
	public function isRequired(array $property, array $values): bool
	{
		return $this->resolveRequired($property, $values, false);
	}

	/**
	 * @param bool $isFormSave Whether the save of a settings form checks the values: it tells the hidden settings and
	 * the empty options it sent, so `Visibility` is not read and no value is not the empty string.
	 */
	private function resolveRequired(array $property, array $values, bool $isFormSave): bool
	{
		$declarations = SettingDeclarations::fromProperty($property);

		if (
			!$isFormSave
			&& $declarations->visibility !== null
			&& $this->skipsHiddenSettings()
			&& $this->evaluate($declarations->visibility, $values, false) === SettingVisibilityState::Hidden
		)
		{
			return false;
		}

		if ($declarations->hasRequiredWhen)
		{
			return
				$declarations->requiredWhen === null
				|| $this->evaluate($declarations->requiredWhen, $values, $isFormSave) !== SettingVisibilityState::Hidden
			;
		}

		return \CBPHelper::getBool($property['Required'] ?? null);
	}

	/**
	 * Errors for the required properties left empty, in the format of {@see \CBPActivity::validateProperties()}.
	 *
	 * @param array $propertiesMap Properties map of the activity, keyed by the property key.
	 * @param array $values Values of the properties, keyed by the property key.
	 * @param array|null $hiddenKeys Keys of the properties the save of a settings form hid; they are not required,
	 * their values are already cleared, and no other property is hidden. Null outside the save of a settings form:
	 * `Visibility` tells the hidden properties.
	 * @return array<int, array{code: string, parameter: string, message: string}>
	 */
	public function validate(array $propertiesMap, array $values, ?array $hiddenKeys = null): array
	{
		$hidden = array_fill_keys($hiddenKeys ?? [], true);
		$errors = [];
		foreach ($propertiesMap as $key => $property)
		{
			if (
				is_array($property)
				&& \CBPHelper::isEmptyValue($values[$key] ?? null)
				&& !isset($hidden[$key])
				&& $this->resolveRequired($property, $values, $hiddenKeys !== null)
			)
			{
				$errors[] = [
					'code' => 'NotExist',
					'parameter' => 'FieldValue',
					'message' => $this->getEmptyPropertyMessage((string)($property['Name'] ?? '')),
				];
			}
		}

		return $errors;
	}

	private function evaluate(
		SettingVisibility|SettingRequiredWhen $declaration,
		array $values,
		bool $isFormSave,
	): SettingVisibilityState
	{
		$inputs = [];
		foreach ($declaration->inputs as $key => $input)
		{
			$value = $values[$key] ?? null;
			// a select saves its empty option as no value: it stands for the empty string the input allows
			if (!$isFormSave && $value === null && array_key_exists($key, $values) && $input->allowsEmptyString())
			{
				$value = '';
			}
			$inputs[$key] = $input->readValue($value);
		}

		return $this->evaluator->evaluate($declaration, $inputs);
	}

	private function skipsHiddenSettings(): bool
	{
		$this->skipHiddenSettings ??= FieldsFrameworkFeature::isEnabled();

		return $this->skipHiddenSettings;
	}

	private function getEmptyPropertyMessage(string $name): string
	{
		Loc::loadMessages(dirname(__DIR__, 3) . '/Activity/BaseActivity.php');

		return (string)Loc::getMessage('BIZPROC_BA_EMPTY_PROP', ['#PROPERTY#' => $name]);
	}
}
