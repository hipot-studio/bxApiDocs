<?php

namespace Bitrix\Mobile\Menu\ToolUsage;

use Bitrix\Mobile\Tab\Manager;

/**
 * Tool ids that may be tracked: every configured tab, regardless of its availability to the user.
 *
 * @internal
 */
final class AllowedToolsCollector
{
	private const EXCLUDED_TABS = ['chat', 'menu', 'stream'];

	/** @var \Closure(): Manager */
	private \Closure $managerFactory;

	/**
	 * @param (\Closure(): Manager)|null $managerFactory
	 */
	public function __construct(?\Closure $managerFactory = null)
	{
		$this->managerFactory = $managerFactory ?? static fn(): Manager => Manager::createManaged();
	}

	/**
	 * @return list<string>
	 */
	public function collect(): array
	{
		$manager = ($this->managerFactory)();
		$toolIds = [];

		foreach ($manager->getAllTabIDs(true) as $tabId)
		{
			if (in_array($tabId, self::EXCLUDED_TABS, true))
			{
				continue;
			}

			$tabInstance = $manager->getTabInstance($tabId);
			if ($tabInstance === null)
			{
				continue;
			}

			$toolIds[] = $tabInstance->getId();
		}

		return $toolIds;
	}
}
