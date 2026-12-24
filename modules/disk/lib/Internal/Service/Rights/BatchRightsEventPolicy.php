<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Rights;

use Bitrix\Disk\Integration\Collab\CollabHandlers;
use Bitrix\Main\EventManager;

/** @internal Whether batch events preserve the installed single-object rights policy. */
final class BatchRightsEventPolicy
{
	public static function supportsBatch(): bool
	{
		$installed = [];
		foreach (['OnRetrievingUserRights', 'OnPreloadUserRights'] as $event)
		{
			$handlers = EventManager::getInstance()->findEventHandlers('disk', $event);
			foreach ($handlers as $handler)
			{
				if (
					isset($handler['CALLBACK'])
					|| ltrim($handler['TO_CLASS'] ?? '', '\\') !== CollabHandlers::class
					|| ($handler['TO_METHOD'] ?? '') !== lcfirst($event)
				)
				{
					return false;
				}
			}
			// A repeated registration of the same handler (e.g. with and without a leading backslash)
			// computes the same rights from the same event parameters, so only its presence matters.
			$installed[] = $handlers !== [];
		}

		// This built-in pair applies the same collaber policy to single and batch rights.
		return $installed[0] === $installed[1];
	}
}
