<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * Allowed values of the button style (DTO-01): the ui.buttons palette and nothing else.
 *
 * The list mirrors \Bitrix\UI\Buttons\Color. It is kept here instead of read from the ui module on
 * purpose: the entity layer stays free of an optional module dependency, so the very same config is
 * valid on every portal and the validation verdict does not depend on whether ui is installed.
 */
enum ButtonStyle: string
{
	case Primary = 'ui-btn-primary';
	case PrimaryDark = 'ui-btn-primary-dark';
	case Secondary = 'ui-btn-secondary';
	case Success = 'ui-btn-success';
	case SuccessLight = 'ui-btn-success-light';
	case Danger = 'ui-btn-danger';
	case DangerDark = 'ui-btn-danger-dark';
	case DangerLight = 'ui-btn-danger-light';
	case Light = 'ui-btn-light';
	case LightBorder = 'ui-btn-light-border';
	case Link = 'ui-btn-link';

	/**
	 * @return list<string>
	 */
	public static function values(): array
	{
		return array_map(static fn(self $style) => $style->value, self::cases());
	}
}
