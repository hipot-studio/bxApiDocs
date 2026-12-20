<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\UI\EntitySelector;

use Bitrix\Im\Integration\Vibecodeconnector\Catalog;
use Bitrix\Im\V2\Application\Features;
use Bitrix\Im\V2\Chat\CopilotChat;
use Bitrix\Im\V2\Entity\User\User;
use Bitrix\Im\V2\Integration\Socialnetwork\Collab\Collab;

class SectionList
{
	/**
	 * @return list<string>
	 */
	public function searchIds(int $userId): array
	{
		$ids = ['default'];

		// The navigation menu hides tasks while folders are on. Search keeps them.
		if (Features::isTasksRecentListAvailable())
		{
			$ids[] = 'tasksTask';
		}

		if (Collab::isAvailable())
		{
			$ids[] = 'collab';
		}

		if (!Features::isChatFoldersWebAvailableForUser($userId))
		{
			return $ids;
		}

		if (Features::isMeetingsFolderAvailable())
		{
			$ids[] = 'calendar';
		}

		if (Features::isVibecodeAppsFolderAvailable() && Catalog::isAvailableForUser($userId))
		{
			$ids[] = 'vibecodeApp';
		}

		return $ids;
	}

	/**
	 * @return list<string>
	 */
	public function forwardIds(int $userId): array
	{
		// Collab stays even when opening a collab is unavailable. Search is the list that checks it.
		$ids = ['all', 'default', 'tasksTask', 'collab'];

		$user = User::getInstance($userId);
		if (!$user->isExtranet() && !$user->isCollaber())
		{
			$ids[] = 'openChannel';
		}

		if (CopilotChat::isAvailable() && CopilotChat::isActive())
		{
			$ids[] = 'copilot';
		}

		return $ids;
	}
}
