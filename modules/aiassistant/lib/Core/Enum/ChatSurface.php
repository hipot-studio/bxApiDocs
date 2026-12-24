<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

/**
 * Surface the user entered the assistant from, as a tracing dimension of Marta.
 *
 * The values are the closed list of Marta and must stay literally equal to it: anything outside
 * the list is dropped on the other side, and the dimension is silently lost.
 */
enum ChatSurface: string
{
	case General = 'general';
	case Sidebar = 'sidebar';
	case MobileWeb = 'mobile_web';
	case MobileApp = 'mobile_app';
}
