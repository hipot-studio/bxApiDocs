<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Config\Enum;

/**
 * Levels of the tooltip gate hierarchy.
 *
 * The backed value is the analytics block reason sent when the level keeps a tooltip closed,
 * so a level can never carry two reasons. `PortalRestricted` is not a hierarchy level:
 * it is the precondition that AI is allowed in the portal zone at all.
 */
enum TooltipGateLevel: string
{
	case PortalRestricted = 'R-BLOCK-003';
	case Triggers = 'R-BLOCK-005';
	case Tooltips = 'R-BLOCK-006';
	case LegacyMartaTooltips = 'R-BLOCK-007';
	case IndividualTrigger = 'R-BLOCK-008';

	public function getBlockReason(): string
	{
		return $this->value;
	}
}
