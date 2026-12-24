<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Activity;

use Bitrix\Bizproc\Internal\Entity\Activity\SettingDepends;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingDependsCases;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingVisibilityState;

/**
 * Options of a setting that depend on other settings of the same activity.
 *
 * `Inputs` and `When` of the declaration mean what they mean in the visibility declaration and are evaluated by
 * {@see SettingsVisibilityEvaluator}. While the condition is met, the setting offers the `Options` of the
 * declaration - a subset of the options of the setting itself; otherwise, and whenever the state is unknown, it
 * offers its full set. A declaration with `Cases` reads its cases in order: an unknown state stops the reading with
 * the full set, a hidden case passes to the next one, the first met case gives its `Options`. The caption `Name` is
 * drawn by the client only.
 */
final class SettingsDependsEvaluator
{
	/**
	 * @param array $values Values of the inputs, keyed by the keys of `Inputs`.
	 * @return array|null Active options, or null for the full set of the setting.
	 */
	public function evaluate(SettingDepends|SettingDependsCases $depends, array $values): ?array
	{
		return $this->evaluateCase($depends, $values)?->options;
	}

	/**
	 * @param array $values Values of the inputs, keyed by the keys of `Inputs`.
	 * @return SettingDepends|null The met case (the single form is its own case), or null when the state is unknown
	 * or no case is met.
	 */
	public function evaluateCase(SettingDepends|SettingDependsCases $depends, array $values): ?SettingDepends
	{
		$visibilityEvaluator = new SettingsVisibilityEvaluator();
		$cases = $depends instanceof SettingDependsCases ? $depends->cases : [$depends];
		foreach ($cases as $case)
		{
			$state = $visibilityEvaluator->evaluate($case, $values);
			if ($state === SettingVisibilityState::Unknown)
			{
				return null;
			}
			if ($state === SettingVisibilityState::Visible)
			{
				return $case;
			}
		}

		return null;
	}
}
