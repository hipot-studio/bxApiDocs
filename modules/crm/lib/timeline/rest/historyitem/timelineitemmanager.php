<?php

namespace Bitrix\Crm\Timeline\Rest\HistoryItem;

use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Timeline\Context;
use Bitrix\Crm\Service\Timeline\Item;
use Bitrix\Crm\Service\Timeline\Item\CardReader;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\Timeline\TimelineManager;
use Bitrix\Crm\Traits\Singleton;
use Bitrix\Crm\Service\Timeline\Item\Factory;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;

class TimelineItemManager
{
	use Singleton;

	private Factory\HistoryItem $itemFactory;

	public function __construct()
	{
		 $this->itemFactory = Container::getInstance()->getTimelineHistoryItemFactory();
	}

	public function addAssociatedEntityDataToTimelineRows(array $rows, UserPermissions $userPermissions): array
	{
		TimelineManager::prepareDisplayData(
			$rows,
			$userPermissions->getUserId(),
			null,
			false,
			['type' => Context::REST]
		);

		return $rows;
	}

	/**
	 * @param LegacyHistoryGuard|null $guard the guard of the page that has read the pipelines of the records the
	 *     entries are bound to: an entry that reads its client while it is drawn asks nothing by itself
	 */
	public function makeTimelineItem(
		array $timelineRow,
		UserPermissions $userPermissions,
		ItemIdentifier $identifier,
		?LegacyHistoryGuard $guard = null,
	): Item
	{
		$context = new Context(
			$identifier,
			Context::REST,
			$userPermissions->getUserId(),
		);
		if ($guard !== null)
		{
			CardReader::rememberRecordsOfEntries(
				$context,
				$guard,
				[(int)$timelineRow['ID'] => array_values((array)($timelineRow['BINDINGS'] ?? []))],
				[],
			);
		}

		return $this->itemFactory::createItem($context, $timelineRow);
	}
}