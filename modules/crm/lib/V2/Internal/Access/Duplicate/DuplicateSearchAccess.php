<?php

namespace Bitrix\Crm\V2\Internal\Access\Duplicate;

final class DuplicateSearchAccess
{
	private readonly \Closure $accessResolver;

	/**
	 * @param null|\Closure(int, int): bool $accessResolver
	 */
	public function __construct(
		private readonly DuplicateSearchAvailability $availability = new DuplicateSearchAvailability(),
		?\Closure $accessResolver = null,
	)
	{
		$this->accessResolver = $accessResolver ?? static fn(int $entityTypeId, int $userId): bool
			=> (new SearchAccess())->canRead($userId, $entityTypeId);
	}

	public function isAvailable(int $entityTypeId, int $userId): bool
	{
		if (!$this->availability->isEnabled())
		{
			return false;
		}

		return ($this->accessResolver)($entityTypeId, $userId);
	}
}
