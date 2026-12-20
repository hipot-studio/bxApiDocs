<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Im\EventHandler;

use Bitrix\Im\Recent;
use Bitrix\Im\V2\Chat\ExternalChat\Event\GetUsersForRecentEvent;
use Bitrix\Main\EventResult;
use Bitrix\Vibecodeconnector\Public\Provider\AppChatProvider;

final class GetUsersForRecent
{
	public static function execute(GetUsersForRecentEvent $event, ?AppChatProvider $provider = null): ?EventResult
	{
		$provider ??= new AppChatProvider();
		$chat = $event->getChat();
		$catalogItemId = (int)$chat->getEntityId();
		$chatId = (int)$chat->getChatId();
		$userIds = $provider->filterRecentUserIds(
			$catalogItemId,
			$chatId,
			static fn (): array => Recent::getUsersOutOfRecent($chat),
		);
		if ($userIds === null)
		{
			return null;
		}

		return new EventResult(EventResult::SUCCESS, ['userIds' => array_combine($userIds, $userIds)]);
	}
}
