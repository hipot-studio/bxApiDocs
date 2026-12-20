<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\UI\EntitySelector;

use Bitrix\UI\EntitySelector\BaseProvider;
use InvalidArgumentException;

class EntitySelectorAllowlist
{
	public function get(string $entityId): ?AllowlistEntry
	{
		foreach ($this->entries() as $entry)
		{
			if (strcasecmp($entityId, $entry->entityId()) === 0)
			{
				return $entry;
			}
		}

		return null;
	}

	/**
	 * @return list<AllowlistEntry>
	 */
	public function entries(): array
	{
		return [
			$this->recentEntry(),
		];
	}

	public function assertProviderClass(string $class): void
	{
		if (!$this->isAllowedProviderClass($class))
		{
			throw new InvalidArgumentException(SearchError::SEARCH_ENTITY_NOT_ALLOWED);
		}
	}

	private function recentEntry(): AllowlistEntry
	{
		return new AllowlistEntry(
			'im-recent-v2',
			RecentProvider::class,
			['fillRecentItems'],
			[],
			'IM_CHAT_SEARCH',
		);
	}

	private function isAllowedProviderClass(string $class): bool
	{
		if (!str_starts_with($class, 'Bitrix\\Im\\'))
		{
			return false;
		}

		try
		{
			// Autoload errors repeat the class name; the refusal stays a fixed code.
			return is_a($class, BaseProvider::class, true)
				&& is_a($class, SearchCompleteness::class, true);
		}
		catch (\Throwable)
		{
			return false;
		}
	}
}
