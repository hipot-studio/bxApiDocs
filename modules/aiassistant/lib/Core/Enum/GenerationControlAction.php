<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

/**
 * The answer of the generationControl endpoint, as Marta reads it:
 *  - Continue: keep generating, poll again after pollAfterMs;
 *  - Interrupt: the user asked to stop, interrupt the turn and confirm with outcome="stopped";
 *  - Terminal: the portal has nothing to control here, switch the control off for this request.
 *
 * Terminal is also how the endpoint refuses. It answers HTTP 200 in every case: on production nginx
 * rewrites the body of a non-200 response, and an answer Marta cannot parse is classified as a
 * transient glitch, which would leave it polling until the turn ends instead of standing down.
 */
enum GenerationControlAction: string
{
	case Continue = 'continue';
	case Interrupt = 'interrupt';
	case Terminal = 'terminal';
}
