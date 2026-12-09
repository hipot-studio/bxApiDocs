<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Enum;

/**
 * Origin of an agent graph write request, threaded through the shared validator and forward converter.
 *
 * The external REST agent is the only transport of the AI-facing graph model in this module. Marta is the
 * internal fail-closed default profile: an entry that does not name its source is held to the stricter
 * Marta branches and is never let into the REST-only frame overlay - the value is the cross-cutting gate
 * for those branches, not a pipeline fork. No Marta transport is left in the module.
 */
enum RequestSource: string
{
	case Rest = 'rest';
	case Marta = 'marta';
}
