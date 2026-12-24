<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * Allowed values of the button style: three colours of the ui.buttons palette, each of them a meaning of the
 * answer ({@see ButtonDecision}).
 *
 * The values mirror \Bitrix\UI\Buttons\Color. They are kept here instead of read from the ui module on
 * purpose: the entity layer stays free of an optional module dependency, so the very same config is
 * valid on every portal and the validation verdict does not depend on whether ui is installed.
 */
enum ButtonStyle: string
{
	case Success = 'ui-btn-success';
	case Danger = 'ui-btn-danger';
	case LightBorder = 'ui-btn-light-border';

	/**
	 * @return list<string>
	 */
	public static function values(): array
	{
		return array_map(static fn(self $style) => $style->value, self::cases());
	}
}
