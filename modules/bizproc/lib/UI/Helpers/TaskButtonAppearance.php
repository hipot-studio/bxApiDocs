<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\UI\Helpers;

use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\ButtonStyle;

/**
 * Classes of a task button. STYLE comes from the process template through CBPDocument::getTaskControls()
 * and goes straight into the class attribute, so it is printed only after ButtonStyle confirms it.
 * A button with a palette of its own carries no icon: the icon belongs to the legacy choice by status.
 */
final class TaskButtonAppearance
{
	public static function classes(array $control, bool $withIcon = true): string
	{
		$style = is_string($control['STYLE'] ?? null) ? ButtonStyle::tryFrom($control['STYLE']) : null;
		if ($style !== null)
		{
			return 'ui-btn ' . $style->value;
		}

		$isDecline = in_array(
			(int)($control['TARGET_USER_STATUS'] ?? 0),
			[\CBPTaskUserStatus::No, \CBPTaskUserStatus::Cancel],
			true,
		);
		$classes = 'ui-btn ' . ($isDecline ? 'ui-btn-danger' : 'ui-btn-success');

		if ($withIcon)
		{
			$classes .= $isDecline ? ' ui-btn-icon-cancel' : ' ui-btn-icon-done';
		}

		return $classes;
	}
}
