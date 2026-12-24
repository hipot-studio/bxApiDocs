<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

/**
 * Keyboard actions of the im module the assistant uses: Bitrix\Im\Bot\Keyboard::addButton().
 */
enum ButtonAction: string
{
	case Send = 'SEND';
	case Put = 'PUT';
}
