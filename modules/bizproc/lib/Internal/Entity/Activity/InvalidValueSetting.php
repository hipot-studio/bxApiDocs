<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity;

/**
 * A setting of an activity form whose value its `Depends` no longer offers, to be cleared or replaced on save
 * as its `OnInvalid` tells.
 */
final readonly class InvalidValueSetting
{
	/**
	 * @param string $fieldName `FieldName` of the setting.
	 * @param mixed $value Value the setting gets: the applicable `Default` for `default`, null for `clear`.
	 */
	public function __construct(
		public string $fieldName,
		public SettingInvalidValuePolicy $policy,
		public mixed $value,
	) {}
}
