<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Visit;

/**
 * The agent retrying the delete of a visit whose runs were held when CRM deleted its activity for good, see
 * {@see VisitHookRetry}. The activity is gone by then, so the retry reads only the visit and its stop.
 */
class VisitDeleteRetry extends VisitHookRetry
{
	public const AGENT_NAME =
		'Bitrix\\StaffTrack\\Infrastructure\\Agent\\Delivery\\VisitDeleteRetryAgent::retry(%d, %d);'
	;

	protected function getAgentNameFormat(): string
	{
		return self::AGENT_NAME;
	}
}
