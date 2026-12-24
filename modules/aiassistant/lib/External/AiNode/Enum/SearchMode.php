<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Enum;

// Search depth on the Marta wire. Deep adds the page reading tool to the agent; the reading itself is
// not a separate flag anywhere in the chain, it follows from the mode.
enum SearchMode: string
{
	case Simple = 'simple';
	case Deep = 'deep';
	case UserPages = 'user_pages';
	case DeepWithUserPages = 'deep_with_user_pages';
}
