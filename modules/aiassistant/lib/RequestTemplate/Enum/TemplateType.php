<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Enum;

/**
 * What a catalog record is: part of the system set delivered with the module, or one a user wrote.
 *
 * Both kinds share one table, so this is the only thing telling them apart - and the reason search,
 * favorites and run counters are one piece of code for the two. Editing and deleting look at it as
 * well: a system record is changed by the loading of the set alone.
 */
enum TemplateType: string
{
	case System = 'system';
	case Personal = 'personal';
}
