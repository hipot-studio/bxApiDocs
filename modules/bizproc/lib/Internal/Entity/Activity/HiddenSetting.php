<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity;

/**
 * A setting of an activity form its `Visibility` hides by the values of the form.
 */
final readonly class HiddenSetting
{
	/**
	 * @param string|null $fieldName `FieldName` of the setting, null without one.
	 * @param mixed $default `Default` of the setting, null without one.
	 */
	public function __construct(
		public ?string $fieldName,
		public mixed $default,
		public SettingHiddenValuePolicy $onHidden,
	) {}
}
