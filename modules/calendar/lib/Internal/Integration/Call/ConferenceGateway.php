<?php

declare(strict_types=1);

namespace Bitrix\Calendar\Internal\Integration\Call;

use Bitrix\Call\Conference;
use Bitrix\Im\V2\Service\Context;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\SyncConnector\Public\Command\Conference\PlanConferenceCommand;

final class ConferenceGateway
{
	public static function isSyncEnabled(): bool
	{
		return Loader::includeModule('call')
			&& method_exists(Conference::class, 'isSyncCreationEnabled')
			&& Conference::isSyncCreationEnabled();
	}

	public static function create(array $fields, ?int $contextUserId): Result
	{
		$context = $contextUserId === null ? null : (new Context())->setUserId($contextUserId);

		return Conference::add($fields, $context);
	}

	public static function getLink(string $alias, int $ownerId, string $legacyLink): ?string
	{
		$conference = Conference::getByAlias($alias);
		if (!$conference || !method_exists($conference, 'isSync') || !$conference->isSync())
		{
			return $legacyLink;
		}

		$link = $conference->getPublicLink();
		if ($link !== '')
		{
			return $link;
		}
		if (!Loader::includeModule('syncconnector') || !class_exists(PlanConferenceCommand::class))
		{
			return null;
		}

		// Retry the saved operation after an interrupted booking; never create another conference here.
		$result = (new PlanConferenceCommand($conference->getId(), $ownerId))->run();

		return $result->isSuccess() ? $result->getData()['link'] : null;
	}
}
