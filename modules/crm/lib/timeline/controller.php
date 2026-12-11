<?php

namespace Bitrix\Crm\Timeline;

use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Timeline\Context;
use Bitrix\Crm\Service\Timeline\Item\CardReader;
use Bitrix\Crm\Service\Timeline\Repository\IgnoredItemsRules;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment;
use Bitrix\Main;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;

class Controller
{
	/**
	 * Get an instance of the controller
	 *
	 * @return static
	 */
	public static function getInstance()
	{
		if (!ServiceLocator::getInstance()->has(static::getServiceLocatorIdentifier()))
		{
			$instance = new static();
			ServiceLocator::getInstance()->addInstance(static::getServiceLocatorIdentifier(), $instance);
		}

		return ServiceLocator::getInstance()->get(static::getServiceLocatorIdentifier());
	}

	protected static function getServiceLocatorIdentifier(): string
	{
		return Container::getIdentifierByClassName(static::class);
	}

	/**
	 * Prepare data about an timeline entry. The data is used in interface to display timeline event
	 *
	 * @param array $data
	 * @param array|null $options = [
	 *     'ENABLE_USER_INFO' => false, // prepare detailed author info (link, image, name). Disabled by default
	 * ];
	 *
	 * @return array
	 */
	public function prepareHistoryDataModel(array $data, array $options = null)
	{
		if(!is_array($options))
		{
			$options = array();
		}

		if(isset($options['ENABLE_USER_INFO']) && $options['ENABLE_USER_INFO'] === true)
		{
			self::prepareAuthorInfo($data);
		}

		if(isset($data['CREATED']) && $data['CREATED'] instanceof DateTime)
		{
			$data['CREATED_SERVER'] = $data['CREATED']->format('Y-m-d H:i:s');
		}

		unset($data['SETTINGS']);
		return $data;
	}
	public static function prepareAuthorInfo(array &$item)
	{
		$items = array($item);
		self::prepareAuthorInfoBulk($items);
		$item = $items[0];
	}
	public static function prepareAuthorInfoBulk(array &$items)
	{
		$userMap = array();
		foreach($items as $ID => &$item)
		{
			if(!is_array($item))
			{
				continue;
			}

			$authorID = isset($item['AUTHOR_ID']) ? (int)$item['AUTHOR_ID'] : 0;
			if($authorID <= 0)
			{
				continue;
			}

			if(!isset($userMap[$authorID]))
			{
				$userMap[$authorID] = array();
			}
			$userMap[$authorID][] = $ID;
		}
		unset($item);

		if(!empty($userMap))
		{
			$userIDs = array_keys($userMap);
			$users = Container::getInstance()->getUserBroker()->getBunchByIds($userIDs);
			foreach ($users as $user)
			{
				$userID = (int)$user['ID'];

				$userName = \CUser::FormatName(\CSite::getNameFormat(), $user, true, false);

				foreach($userMap[$userID] as $ID)
				{
					$items[$ID]['AUTHOR'] = array(
						'FORMATTED_NAME' => $userName,
						'SHOW_URL' => (string)$user['SHOW_URL'],
					);

					if (isset($user['PHOTO_URL']))
					{
						$items[$ID]['AUTHOR']['IMAGE_URL'] = (string)$user['PHOTO_URL'];
					}
				}
			}
		}
	}

	/**
	 * @deprecated
	 * @see Controller::sendPullEventOnAdd(), Controller::sendPullEventOnUpdate(), Controller::sendPullEventOnDelete()
	 */
	protected static function pushHistoryEntry($entryID, $tagName, $command)
	{
		if(!Main\Loader::includeModule('pull'))
		{
			return;
		}

		$params = array('TAG' => $tagName);
		$historyItem = static::historyItemForEverybody((int)$entryID);
		if ($historyItem !== null)
		{
			$params['HISTORY_ITEM'] = $historyItem;
		}

		\CPullWatch::AddToStack(
			$tagName,
			array(
				'module_id' => 'crm',
				'command' => $command,
				'params' => $params,
			)
		);
	}

	/**
	 * The display data of an entry for a push to a tag. The tag is listened to by everybody who keeps the record
	 * open, so the reader is not known: a change of a field that carries a setting is not pushed at all, and an
	 * entry about an event goes without the values of such fields.
	 *
	 * @return array<string, mixed>|null
	 */
	protected static function historyItemForEverybody(int $entryId): ?array
	{
		try
		{
			$entry = TimelineEntry::getByID($entryId);
			$guard = new LegacyHistoryGuard();
			$readerId = LegacyHistoryGuard::READER_UNKNOWN;
			if (!is_array($entry) || $guard->isBoundEntryClosed($entry, $readerId))
			{
				return null;
			}

			$bound = null;
			$bindings = static function () use (&$bound, $entryId): array {
				return $bound ??= self::recordsOfEntry($entryId);
			};
			$entry = $guard->withoutClosedSnapshotsOfBoundEntry($entry, $bindings, $readerId);
			LegacyRowConcealment::forUnknownReader(static function () use (&$entry): void {
				TimelineManager::prepareItemDisplayData($entry);
			});

			return $guard->withoutClosedDisplayValuesOfBoundEntry($entry, $bindings, $readerId);
		}
		finally
		{
			// Nobody reads a message of a tag anew: what the guard noted here is about no other message.
			LegacyRowConcealment::takeNoteOfEverybody();
		}
	}

	/**
	 * @return list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}> the records an entry of the timeline is bound to
	 */
	private static function recordsOfEntry(int $entryId): array
	{
		return array_map(
			static fn (ItemIdentifier $owner): array => [
				'ENTITY_TYPE_ID' => $owner->getEntityTypeId(),
				'ENTITY_ID' => $owner->getEntityId(),
			],
			TimelineEntry::getBindingItemIdentifiers($entryId),
		);
	}

	/**
	 * An entry of the timeline for a message built once for everybody who listens to a tag of an entity type:
	 * no reader is known, so the values of the fields that carry a setting do not go into it.
	 *
	 * @param array<string, mixed> $entry a row of the timeline as the storage gives it
	 * @return array<string, mixed>
	 */
	protected static function withoutValuesClosedToAnybody(array $entry, int $ownerTypeId): array
	{
		return (new LegacyHistoryGuard())->withoutClosedSnapshots(
			$entry,
			$ownerTypeId,
			null,
			LegacyHistoryGuard::READER_UNKNOWN,
		);
	}

	protected static function getDefaultAuthorId()
	{
		return \Bitrix\Crm\Service\SystemUser::getDefaultAuthorId();
	}

	protected static function getCurrentOrDefaultAuthorId(): int
	{
		$context = Container::getInstance()->getContext();

		// 1. The explicitly set context user (delivered by the caller — an explicit
		//    parameter or a local background context) wins.
		// 2. Otherwise the ambient current user is trusted only for interactive
		//    request scopes: in background, automation and AI scopes the current
		//    user is the runner or the triggering session, not necessarily the
		//    actor, so we skip it and use the system author.
		$resolved = (int)($context->getExplicitUserId() ?? 0);
		if ($resolved > 0)
		{
			return $resolved;
		}

		if (!$context->isNonInteractiveScope())
		{
			$currentUserId = $context->getUserId();
			if ($currentUserId > 0)
			{
				return $currentUserId;
			}
		}

		return (int)static::getDefaultAuthorId();
	}

	/**
	 * Create timeline Item object by timeline db item id
	 *
	 * @param Context $context
	 * @param int $timelineEntryId
	 * @return \Bitrix\Crm\Service\Timeline\Item|null
	 */
	protected function createItemByTimelineEntryId(Context $context, int $timelineEntryId):
		?\Bitrix\Crm\Service\Timeline\Item
	{
		if ($timelineEntryId <= 0)
		{
			return null;
		}

		$timelineEntry = $this->getTimelineEntryFacade()->getById($timelineEntryId);
		if (!$timelineEntry)
		{
			return null;
		}
		if ((new IgnoredItemsRules($context))->isTimelineItemIgnored($timelineEntry))
		{
			return null;
		}

		$timelineEntry['IS_FIXED'] = \Bitrix\Crm\Timeline\TimelineEntry::isFixed(
			$timelineEntryId, $context->getEntityTypeId(), $context->getEntityId()
		)  ? 'Y' : 'N';

		// A push is built once for everybody who keeps the card open: its reader is not known, and the pipeline
		// is not asked - the union over the pipelines closes at least as much.
		$isPull = CardReader::isUnknown($context);
		if (!$isPull)
		{
			return $this->buildItemByTimelineEntry($context, $timelineEntry);
		}

		// What an earlier message noted is not about this one, and what this one notes is about no other: the
		// note is taken as soon as the entry is built, and stays with the entry.
		LegacyRowConcealment::takeNoteOfEverybody();
		try
		{
			$item = $this->buildItemByTimelineEntry($context, $timelineEntry);
		}
		finally
		{
			$isCut = LegacyRowConcealment::takeNoteOfEverybody();
		}
		if ($item)
		{
			CardReader::rememberTheCut($item, $isCut);
		}

		return $item;
	}

	private function buildItemByTimelineEntry(Context $context, array $timelineEntry):
		?\Bitrix\Crm\Service\Timeline\Item
	{
		$isPull = CardReader::isUnknown($context);
		$guard = new LegacyHistoryGuard();
		$readerId = CardReader::idOf($context);
		$categoryId = CardReader::pipelineOf($context, $context->getEntityCategoryId());

		if ($guard->isTimelineEntryClosed($timelineEntry, $context->getEntityTypeId(), $categoryId, $readerId))
		{
			return null;
		}

		$timelineEntryArray = [
			$guard->withoutClosedSnapshots($timelineEntry, $context->getEntityTypeId(), $categoryId, $readerId),
		];

		$prepare = static function () use (&$timelineEntryArray, $context, $isPull): void {
			TimelineManager::prepareDisplayData(
				$timelineEntryArray,
				$context->getUserId(),
				$context->getUserPermissions()->getCrmPermissions(),
				!$isPull
			);
		};
		// The headings of the records a push names are built for everybody, not for the author of the hit.
		$isPull ? LegacyRowConcealment::forUnknownReader($prepare) : $prepare();

		$timelineEntry = $timelineEntryArray[0] ?? null; // $timelineEntryArray can be modified in case of insufficient permissions
		if (!$timelineEntry)
		{
			return null;
		}

		if ((int)($timelineEntry['ASSOCIATED_ENTITY_TYPE_ID'] ?? 0) === \CCrmOwnerType::Activity)
		{
			// An entry about an activity is cut by every record it is bound to, as on a page of the card.
			$card = ['ENTITY_TYPE_ID' => $context->getEntityTypeId(), 'ENTITY_ID' => $context->getEntityId()];
			$guard->rememberPipeline($card['ENTITY_TYPE_ID'], $card['ENTITY_ID'], $context->getEntityCategoryId());
			$entryId = (int)($timelineEntry['ID'] ?? 0);
			$timelineEntry = $guard->withoutClosedDisplayValuesOfBoundEntry(
				$timelineEntry,
				static fn (): array => [$card, ...self::recordsOfEntry($entryId)],
				$readerId,
				[$card],
			);
		}
		else
		{
			$timelineEntry = $guard->withoutClosedDisplayValues(
				$timelineEntry,
				$context->getEntityTypeId(),
				$categoryId,
				$readerId,
			);
		}

		// An entry draws its layout as it is created, and names the records it is about by their headings.
		$create = static fn () => Container::getInstance()->getTimelineHistoryItemFactory()::createItem(
			$context,
			$timelineEntry
		);

		return $isPull ? LegacyRowConcealment::forUnknownReader($create) : $create();
	}

	/**
	 * Send pull event about timeline item creation
	 *
	 * @param ItemIdentifier $itemIdentifier
	 * @param int $timelineEntryId
	 * @param int|null $userId
	 * @return void
	 */
	public function sendPullEventOnAdd(ItemIdentifier $itemIdentifier, int $timelineEntryId, int $userId = null): void
	{
		if (!Container::getInstance()->getTimelinePusher()->isDetailsPageChannelActive($itemIdentifier))
		{
			return;
		}

		$item = $this->createItemByTimelineEntryId(
			new Context($itemIdentifier, Context::PULL, $userId),
			$timelineEntryId
		);
		if ($item)
		{
			(new \Bitrix\Crm\Service\Timeline\Item\Pusher($item))->sendAddEvent();
		}
	}

	/**
	 * Send pull event about timeline item modification
	 *
	 * @param ItemIdentifier $itemIdentifier
	 * @param int $timelineEntryId
	 * @param int|null $userId
	 * @return void
	 */
	public function sendPullEventOnUpdate(ItemIdentifier $itemIdentifier, int $timelineEntryId, int $userId = null): void
	{
		if (!Container::getInstance()->getTimelinePusher()->isDetailsPageChannelActive($itemIdentifier))
		{
			return;
		}

		$item = $this->createItemByTimelineEntryId(
			new Context($itemIdentifier, Context::PULL, $userId),
			$timelineEntryId
		);
		if ($item)
		{
			$item->getModel()->setIsFixed(false); // update pull event should be sent about base history item

			(new \Bitrix\Crm\Service\Timeline\Item\Pusher($item))->sendUpdateEvent();
		}
	}

	/**
	 * Send pull event about timeline item deletion
	 *
	 * @param ItemIdentifier $itemIdentifier
	 * @param int $timelineEntryId
	 * @param int|null $userId
	 * @return void
	 */
	public function sendPullEventOnDelete(ItemIdentifier $itemIdentifier, int $timelineEntryId, int $userId = null): void
	{
		$this->sendPullEventsOnDelete($itemIdentifier, [$timelineEntryId], $userId);
	}

	/**
	 * @param int[] $timelineEntryIds
	 */
	public function sendPullEventsOnDelete(
		ItemIdentifier $itemIdentifier,
		array $timelineEntryIds,
		int $userId = null,
	): void
	{
		if (empty($timelineEntryIds))
		{
			return;
		}

		if (!Container::getInstance()->getTimelinePusher()->isDetailsPageChannelActive($itemIdentifier))
		{
			return;
		}

		foreach ($timelineEntryIds as $timelineEntryId)
		{
			$item = \Bitrix\Crm\Service\Timeline\Item\Factory\HistoryItem::createEmptyItem(
				new Context($itemIdentifier, Context::PULL, $userId),
				$timelineEntryId
			);

			(new \Bitrix\Crm\Service\Timeline\Item\Pusher($item))->sendDeleteEvent();
		}
	}

	public function sendPullEventOnPin(
		ItemIdentifier $itemIdentifier,
		int $timelineEntryId,
		bool $isPinned,
		int $userId = null
	)
	{
		if (!Container::getInstance()->getTimelinePusher()->isDetailsPageChannelActive($itemIdentifier))
		{
			return;
		}

		$itemTo = $this->createItemByTimelineEntryId(
			new Context($itemIdentifier, Context::PULL, $userId),
			$timelineEntryId
		);
		if ($itemTo)
		{
			(new \Bitrix\Crm\Service\Timeline\Item\Pusher($itemTo))->sendChangePinnedEvent(
				$isPinned
					? \Bitrix\Crm\Service\Timeline\Item\Pusher::STREAM_HISTORY
					: \Bitrix\Crm\Service\Timeline\Item\Pusher::STREAM_FIXED_HISTORY
				,
				$timelineEntryId
			);
		}
	}

	protected function getTimelineEntryFacade(): TimelineEntry\Facade
	{
		return Container::getInstance()->getTimelineEntryFacade();
	}
}
