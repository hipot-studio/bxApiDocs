<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\Search;

use Bitrix\Im\V2\Integration\Search\Access\OpenCodeReachResolver;

/**
 * Brings the shared access code of a chat to what the reach of the open contexts says about it now.
 */
final class OpenCodeSynchronizer
{
	public function __construct(
		private readonly SearchAdapter $adapter,
		private readonly OpenCodeReachResolver $reachResolver,
	)
	{}

	/**
	 * @return bool Whether the public ACL command was accepted.
	 */
	public function sync(int $chatId): bool
	{
		if ($chatId <= 0)
		{
			return false;
		}

		if (!$this->reachResolver->isReachedById($chatId))
		{
			return $this->adapter->deletePermission(PermissionBuilder::OPEN_ACCESS_CODE, ['=PARAM1' => $chatId]);
		}

		return $this->adapter->addPermission(PermissionBuilder::OPEN_ACCESS_CODE, ['=PARAM1' => $chatId]);
	}
}
