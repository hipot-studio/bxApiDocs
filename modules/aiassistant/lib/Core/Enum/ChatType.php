<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

/**
 * Kind of chat a request came from, as a tracing dimension of Marta.
 *
 * The values are the closed list of Marta and must stay literally equal to it: anything outside
 * the list is dropped on the other side, and the dimension is silently lost.
 */
enum ChatType: string
{
	case Group = 'group';
	case Bot = 'bot';
}
