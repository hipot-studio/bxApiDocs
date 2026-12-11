<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Im;

use Bitrix\Crm\Activity\Provider\Sync;
use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\Activity\Sync\SyncAvailability;
use Bitrix\Im\V2\Application\Features;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\ExternalChat;
use Bitrix\Im\V2\Chat\ExternalChat\Config;
use Bitrix\Im\V2\Chat\ExternalChat\Event\BeforeCreateEvent;
use Bitrix\Im\V2\Chat\ExternalChat\Event\BeforeUsersAddEvent;
use Bitrix\Im\V2\Chat\ExternalChat\Event\FilterUsersByAccessEvent;
use Bitrix\Im\V2\Chat\ExternalChat\Event\RegisterTypeEvent;
use Bitrix\Im\V2\Entity\User\UserGuest;
use Bitrix\Im\V2\Permission;
use Bitrix\Im\V2\Permission\Action;
use Bitrix\Im\V2\SharingLink\ChatLink;
use Bitrix\Im\V2\SharingLink\GuestChatLink;
use Bitrix\Main\EventResult;
use Bitrix\Main\UserTable;

/**
 * @internal
 */
final class SyncChatType
{
	public const ENTITY_TYPE = 'CRM_SYNC';

	public static function onRegisterType(RegisterTypeEvent $event): EventResult
	{
		return new EventResult(EventResult::SUCCESS, [
			'type' => self::ENTITY_TYPE,
			'config' => new Config(
				hasOwnRecentSection: true,
				// im merges the defaults of a chat type under these, so only the difference is listed
				permissions: [Action::ManageGuestLink->value => Chat::ROLE_OWNER],
				isAutoJoinEnabled: true,
				requiresParentMembership: false,
				useDefaultRecentSection: true,
			),
		]);
	}

	/**
	 * The initial members are written without BeforeUsersAdd, and the event sees the raw fields only: im puts
	 * the context user in place of a missing author and expands MEMBER_ENTITIES after it.
	 */
	public static function onBeforeCreate(BeforeCreateEvent $event): EventResult
	{
		$fields = $event->getFields();
		$authorId = (int)($fields['AUTHOR_ID'] ?? 0);
		if ($authorId <= 0 || !empty($fields['MEMBER_ENTITIES']))
		{
			return new EventResult(EventResult::ERROR);
		}

		$userIds = [
			$authorId,
			...(is_array($fields['USERS'] ?? null) ? $fields['USERS'] : []),
			...(is_array($fields['MANAGERS'] ?? null) ? $fields['MANAGERS'] : []),
		];
		if (self::getGuestIds($userIds) !== [])
		{
			return new EventResult(EventResult::ERROR);
		}

		return new EventResult(EventResult::SUCCESS);
	}

	/**
	 * An employee is let in by reading the primary owner of the activity, a guest by participation while the
	 * author of the activity may still host guests in this chat. For a guest acting by themselves im is left to
	 * check the relation, which brings the batch of the relations back here; null for everybody would break
	 * the auto join of the employees. The batch reads raw relations only: the filtered ones would send the
	 * event again.
	 */
	public static function onFilterUsersByAccess(FilterUsersByAccessEvent $event): ?EventResult
	{
		$chat = $event->getChat();
		$userIds = array_map('intval', $event->getUserIds());
		$guestIds = self::getGuestIds($userIds);
		if ($guestIds !== [] && !$event->isBatchRelationFilterContext())
		{
			return null;
		}

		$activity = self::getActivity((int)$chat->getEntityId());
		if ($activity === null)
		{
			return new EventResult(EventResult::SUCCESS, ['userIds' => []]);
		}

		$canGuestsStay = $guestIds !== [] && self::canAuthorHostGuests($chat, $activity);
		$guestIds = array_fill_keys($guestIds, true);
		$usersWithAccess = [];
		foreach ($userIds as $userId)
		{
			$hasAccess = isset($guestIds[$userId])
				? $canGuestsStay
				: Container::getInstance()
					->getUserPermissions($userId)
					->item()
					->canRead($activity['OWNER_TYPE_ID'], $activity['OWNER_ID'])
			;
			if ($hasAccess)
			{
				$usersWithAccess[] = $userId;
			}
		}

		return new EventResult(EventResult::SUCCESS, ['userIds' => $usersWithAccess]);
	}

	/**
	 * A guest gets in only with a guest link of this chat issued by the author of the activity; the rights of
	 * the initiator do not replace the link.
	 */
	public static function onBeforeUsersAdd(BeforeUsersAddEvent $event): EventResult
	{
		$chat = $event->getChat();
		$config = $event->getAddUsersConfig();

		$userIds = array_map('intval', $event->getUserIds());
		$guestIds = self::getGuestIds($userIds);
		if ($guestIds !== [] && !self::isAdmittedByGuestLink($chat, $config->sharingLink))
		{
			$userIds = array_values(array_diff($userIds, $guestIds));
			if ($userIds === [])
			{
				return new EventResult(EventResult::ERROR);
			}
		}

		if ($config->byAutoJoin)
		{
			$config = $config
				->addHiddenUserIds($userIds)
				->setWithMessage(false)
			;
		}

		return new EventResult(EventResult::SUCCESS, ['userIds' => $userIds, 'config' => $config]);
	}

	private static function isAdmittedByGuestLink(ExternalChat $chat, ?ChatLink $link): bool
	{
		$chatId = (int)$chat->getChatId();
		if (
			!$link instanceof GuestChatLink
			|| $link->isRevoked()
			|| $link->isExpired()
			|| $chatId <= 0
			|| $link->getChatId() !== $chatId
		)
		{
			return false;
		}

		$activity = self::getActivity((int)$chat->getEntityId());

		return $activity !== null
			&& (int)$link->getAuthorId() === $activity['AUTHOR_ID']
			&& self::canAuthorHostGuests($chat, $activity)
		;
	}

	/**
	 * The only one who invites guests is the author of the activity, which no update of the activity changes.
	 * Once the chat has another owner the guests are refused; the former owner coming back keeps the relations
	 * that are left, under the rights the author has then.
	 */
	private static function canAuthorHostGuests(ExternalChat $chat, array $activity): bool
	{
		$chatId = (int)$chat->getChatId();
		$authorId = $activity['AUTHOR_ID'];
		if (
			$chatId <= 0
			|| $authorId <= 0
			|| $authorId !== (int)$chat->getAuthorId()
			|| $activity['PROVIDER_ID'] !== Sync::PROVIDER_ID
			|| !in_array($activity['OWNER_TYPE_ID'], SyncAvailability::SUPPORTED_ENTITY_TYPE_IDS, true)
			|| $activity['ASSOCIATED_ENTITY_ID'] !== $chatId
		)
		{
			return false;
		}

		if (!Features::isChatWithGuestsAvailable($authorId))
		{
			return false;
		}

		$authorRelation = $chat->getRelationFacade()
			?->getRawByUserIds([$authorId])
			->filterActiveMembers()
			->getByUserId($authorId, $chatId)
		;
		$neededRole = Permission::getRoleForActionByType($chat->getExtendedType(false), Action::ManageGuestLink);
		if (
			$authorRelation === null
			|| !Permission::compareRole($authorRelation->getRole(), $neededRole)
			|| !Permission::compareRole(
				$authorRelation->getRole(),
				$chat->getManageGuestInvites() ?? Chat::MANAGE_RIGHTS_MANAGERS,
			)
		)
		{
			return false;
		}

		return Container::getInstance()
			->getUserPermissions($authorId)
			->item()
			->canRead($activity['OWNER_TYPE_ID'], $activity['OWNER_ID'])
		;
	}

	/**
	 * One query for any number of users: the user cache of im reads them in chunks.
	 *
	 * @return int[]
	 */
	private static function getGuestIds(array $userIds): array
	{
		$userIds = array_values(array_unique(array_filter(
			array_map('intval', $userIds),
			static fn(int $userId): bool => $userId > 0,
		)));
		if ($userIds === [])
		{
			return [];
		}

		$rows = UserTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $userIds)
			->where('EXTERNAL_AUTH_ID', UserGuest::AUTH_ID)
			->fetchAll()
		;

		return array_map(static fn(array $row): int => (int)$row['ID'], $rows);
	}

	private static function getActivity(int $activityId): ?array
	{
		if ($activityId <= 0)
		{
			return null;
		}

		$row = ActivityTable::query()
			->setSelect(['OWNER_TYPE_ID', 'OWNER_ID', 'PROVIDER_ID', 'AUTHOR_ID', 'ASSOCIATED_ENTITY_ID'])
			->where('ID', $activityId)
			->setLimit(1)
			->fetch()
		;
		if (!$row)
		{
			return null;
		}

		return [
			'OWNER_TYPE_ID' => (int)$row['OWNER_TYPE_ID'],
			'OWNER_ID' => (int)$row['OWNER_ID'],
			'PROVIDER_ID' => (string)$row['PROVIDER_ID'],
			'AUTHOR_ID' => (int)$row['AUTHOR_ID'],
			'ASSOCIATED_ENTITY_ID' => (int)$row['ASSOCIATED_ENTITY_ID'],
		];
	}
}
