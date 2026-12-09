<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\EventHandler;

use Bitrix\Main\Event;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\TaskLinkFeature;
use Throwable;

/**
 * Stamps the moment the feature was switched on for this portal: that moment is the release the onboarding hint is
 * measured against, so no date is hardcoded anywhere.
 *
 * The stamp is taken at the very act of switching the flag on, whoever does it, and never moves afterwards —
 * switching the flag off and on again keeps the first moment. A portal that never had the flag on has no stamp and
 * shows no hint.
 *
 * Nothing escapes the handler: an exception out of here would break the setting of an option of any module.
 */
class FeatureOptionListener
{
	public static function onAfterSetOption(Event $event): void
	{
		try
		{
			if (
				strtolower((string)$event->getParameter('moduleId')) !== 'tasks'
				|| (string)$event->getParameter('name') !== TaskLinkFeature::OPTION_NAME
				|| (string)$event->getParameter('value') !== 'Y'
			)
			{
				return;
			}

			TaskLinkFeature::markEnabled();
		}
		catch (Throwable $exception)
		{
			LogFacade::logThrowable($exception);
		}
	}
}
