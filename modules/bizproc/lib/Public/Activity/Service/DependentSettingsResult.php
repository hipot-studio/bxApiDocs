<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Service;

use Bitrix\Bizproc\Internal\Entity\Activity\HiddenSetting;
use Bitrix\Bizproc\Internal\Entity\Activity\InvalidValueSetting;
use Bitrix\Main\Result;

/**
 * Dependent settings of an activity form: the hidden settings and, as errors of the result, the values outside
 * the active options; `parameter` of the custom data of such an error is the field name. A value outside the
 * active options whose `Depends.OnInvalid` clears or replaces it is no error: the setting is marked instead.
 * The hidden and the marked settings are filled in whether the result has errors or not.
 */
final class DependentSettingsResult extends Result
{
	/**
	 * @param array<string, HiddenSetting> $hiddenSettings Hidden settings by their keys.
	 * @param array<string, InvalidValueSetting> $invalidValueSettings Marked settings by their keys.
	 */
	public function __construct(
		private readonly array $hiddenSettings,
		private readonly array $invalidValueSettings = [],
	)
	{
		parent::__construct();
	}

	/**
	 * @return array<string, HiddenSetting> Hidden settings by their keys.
	 */
	public function getHiddenSettings(): array
	{
		return $this->hiddenSettings;
	}

	/**
	 * @return array<string, InvalidValueSetting> Settings whose value `Depends.OnInvalid` clears or replaces, by
	 * their keys.
	 */
	public function getInvalidValueSettings(): array
	{
		return $this->invalidValueSettings;
	}
}
