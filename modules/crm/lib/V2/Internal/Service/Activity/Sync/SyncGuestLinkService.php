<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Sync;

use Bitrix\Crm\Activity\Provider\Sync;
use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Integration\Im\SyncChatType;
use Bitrix\Im\V2\Application\Features;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\ExternalChat;
use Bitrix\Im\V2\Guest\GuestLinkService;
use Bitrix\Im\V2\Permission;
use Bitrix\Im\V2\Permission\Action;
use Bitrix\Im\V2\SharingLink\GuestChatLink;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

/**
 * The guest link of the chat of a Sync activity, for its author only.
 *
 * GuestLinkService of im is trusted: it checks the guest feature of the author and nothing else, so the
 * activity, its chat and the rights of the author are checked here, as the admission of SyncChatType does.
 *
 * @internal
 */
final class SyncGuestLinkService
{
	/**
	 * The link is the live one of im or a new one: its term is never extended.
	 *
	 * @return Result data: array{url: string, expiresAt: ?string}
	 */
	public function getLink(int $userId, int $activityId): Result
	{
		$result = new Result();

		$activity = $this->getActivity($activityId);
		if ($activity === null || $activity['PROVIDER_ID'] !== Sync::PROVIDER_ID)
		{
			return $result->addError(ErrorCode::getNotFoundError());
		}

		$ownerTypeId = $activity['OWNER_TYPE_ID'];
		if (
			$activity['IS_COMPLETED']
			|| $userId <= 0
			|| $activity['AUTHOR_ID'] !== $userId
			|| !in_array($ownerTypeId, SyncAvailability::SUPPORTED_ENTITY_TYPE_IDS, true)
			|| !Container::getInstance()->getUserPermissions($userId)->item()->canRead(
				$ownerTypeId,
				$activity['OWNER_ID'],
			)
		)
		{
			return $result->addError(ErrorCode::getAccessDeniedError());
		}

		if (!Loader::includeModule('im'))
		{
			return $result->addError(ErrorCode::getModuleNotInstalledError('im'));
		}

		$chatId = $activity['ASSOCIATED_ENTITY_ID'];
		$chat = $chatId > 0 ? Chat::getInstance($chatId) : null;
		if ($chat === null || !$this->canAuthorManageGuestLink($chat, $activityId, $userId))
		{
			return $result->addError(ErrorCode::getAccessDeniedError());
		}

		if (!Features::isChatWithGuestsAvailable($userId))
		{
			return $result->addError(ErrorCode::getFeatureDisabledError());
		}

		$linkResult = GuestLinkService::getInstance()->getOrCreateLink($chat, $userId);
		$link = $linkResult->isSuccess() ? $linkResult->getResult() : null;
		if (!$link instanceof GuestChatLink)
		{
			return $result->addErrors($linkResult->getErrors() ?: [ErrorCode::getGeneralError()]);
		}

		return $result->setData([
			'url' => $link->getInviteUrl(),
			'expiresAt' => $link->getDateExpire()?->format(\DateTimeInterface::ATOM),
		]);
	}

	private function canAuthorManageGuestLink(Chat $chat, int $activityId, int $authorId): bool
	{
		$chatId = (int)$chat->getChatId();
		if (
			!$chat instanceof ExternalChat
			|| $chatId <= 0
			|| $chat->getExtendedType(false) !== SyncChatType::ENTITY_TYPE
			|| (int)$chat->getEntityId() !== $activityId
			|| (int)$chat->getAuthorId() !== $authorId
		)
		{
			return false;
		}

		$authorRelation = $chat->getRelationFacade()
			?->getRawByUserIds([$authorId])
			->filterActiveMembers()
			->getByUserId($authorId, $chatId)
		;
		$neededRole = Permission::getRoleForActionByType($chat->getExtendedType(false), Action::ManageGuestLink);

		return $authorRelation !== null
			&& Permission::compareRole($authorRelation->getRole(), $neededRole)
			&& Permission::compareRole(
				$authorRelation->getRole(),
				$chat->getManageGuestInvites() ?? Chat::MANAGE_RIGHTS_MANAGERS,
			);
	}

	private function getActivity(int $activityId): ?array
	{
		if ($activityId <= 0)
		{
			return null;
		}

		$row = ActivityTable::query()
			->setSelect(['OWNER_TYPE_ID', 'OWNER_ID', 'PROVIDER_ID', 'AUTHOR_ID', 'ASSOCIATED_ENTITY_ID', 'COMPLETED'])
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
			'IS_COMPLETED' => in_array($row['COMPLETED'], ['Y', true], true),
		];
	}
}
