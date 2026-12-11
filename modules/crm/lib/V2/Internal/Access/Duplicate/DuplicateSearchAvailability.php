<?php

namespace Bitrix\Crm\V2\Internal\Access\Duplicate;

use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\DuplicateSearch;

final class DuplicateSearchAvailability
{
	/**
	 * @param null|\Closure(): bool $stateResolver
	 */
	public function __construct(private readonly ?\Closure $stateResolver = null)
	{
	}

	public function isEnabled(): bool
	{
		try
		{
			if (!class_exists(DuplicateSearch::class))
			{
				return true;
			}

			return ($this->stateResolver ?? static fn(): bool => Feature::enabled(DuplicateSearch::class))();
		}
		catch (\Throwable)
		{
			return false;
		}
	}
}
