<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity;

use Bitrix\Bizproc\Internal\Service\TemplateChange\TemplateChangeDiffBuilder;

/**
 * The passport of an activity setting as the history of a template reads it: its title, how its value is shown,
 * when it is hidden and which of its values a person leaves without choosing them.
 */
final readonly class SettingDescriptor
{
	/**
	 * @param mixed $type `Type` of the setting, null without one.
	 * @param mixed $options `Options` of the setting, null without them.
	 * @param mixed $historyProperties `HistoryProperties` of the setting, null without them.
	 * @param bool $hidden Whether a setting naming `HistoryProperties` is hidden statically, by `Hidden` or
	 *     `Settings.Hidden`; the mark matters to the history only together with them.
	 * @param array $unchosenValues The `Default` and the `ClearedValue` the setting declares.
	 */
	private function __construct(
		public string $title,
		public mixed $type,
		public mixed $options,
		public mixed $historyProperties,
		public bool $hidden,
		public ?SettingVisibility $visibility,
		private array $unchosenValues,
	) {}

	/**
	 * Builds the descriptor of a setting titled `$title` from its field of a map.
	 */
	public static function fromField(string $title, array $field): self
	{
		$unchosenValues = [];
		foreach (['Default', 'ClearedValue'] as $key)
		{
			if (array_key_exists($key, $field))
			{
				$unchosenValues[] = $field[$key];
			}
		}

		return new self(
			$title,
			$field['Type'] ?? null,
			$field['Options'] ?? null,
			$field['HistoryProperties'] ?? null,
			array_key_exists('HistoryProperties', $field)
				&& (($field['Hidden'] ?? null) === true || ($field['Settings']['Hidden'] ?? null) === true),
			SettingDeclarations::fromProperty($field)->visibility,
			$unchosenValues,
		);
	}

	/**
	 * Whether a value is the default of the setting or the value the setting is cleared to. A template keeps
	 * a number of a setting as a string or as a number, depending on the editor that saved it; other values
	 * are compared as the template history compares them.
	 */
	public function isUnchosenValue(mixed $value): bool
	{
		foreach ($this->unchosenValues as $unchosen)
		{
			$isSame = is_scalar($value) && is_scalar($unchosen)
				? (string)$value === (string)$unchosen
				: TemplateChangeDiffBuilder::isSameValue($value, $unchosen)
			;
			if ($isSame)
			{
				return true;
			}
		}

		return false;
	}
}
