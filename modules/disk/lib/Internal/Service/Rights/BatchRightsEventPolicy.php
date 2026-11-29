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
		$counts = [];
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
			$counts[] = count($handlers);
		}

		// This built-in pair applies the same collaber policy to single and batch rights.
		return $counts[0] === $counts[1] && $counts[0] <= 1;
	}
}
