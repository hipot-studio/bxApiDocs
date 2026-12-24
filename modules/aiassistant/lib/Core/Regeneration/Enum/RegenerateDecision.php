<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Regeneration\Enum;

/**
 * Verdict of this module on one repeat attempt. Accepted means the generation started, ignored
 * means the attempt is refused and the user is told nothing more by the client, error means the
 * attempt failed and the client is free to say so.
 *
 * The values are the strings of the contract with im. They are declared here instead of imported
 * from im on purpose: the contract passes strings, so a hard dependency on the version of im that
 * owns its own enum would buy nothing.
 */
enum RegenerateDecision: string
{
	case Accepted = 'accepted';
	case Ignored = 'ignored';
	case Error = 'error';
}
