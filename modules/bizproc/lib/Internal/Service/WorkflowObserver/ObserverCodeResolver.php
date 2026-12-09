<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowObserver;

use Bitrix\Main\UserTable;

/**
 * Resolves the parsed codes of the observers API into users, keeping the source of every id: an explicit code wins
 * over a group (ADR § 3 «Отсев и приоритет»).
 *
 * @internal
 */
final class ObserverCodeResolver
{
	private const ACTIVITY_CHUNK_SIZE = 500;

	/**
	 * Explicit codes give their user without queries; any other code is resolved by \CBPHelper::extractUsers() one
	 * by one, so that the source of an id is known.
	 *
	 * @param list<ObserverCode> $codes
	 * @param array $documentId complex document id of the process
	 * @return array<int, bool> user id => whether an explicit code gave it
	 */
	public function resolve(array $codes, array $documentId): array
	{
		$userIds = [];
		foreach ($codes as $code)
		{
			if ($code->isExplicit)
			{
				if ($code->explicitUserId > 0)
				{
					$userIds[$code->explicitUserId] = true;
				}

				continue;
			}

			foreach ((array)\CBPHelper::extractUsers($code->code, $documentId, false) as $userId)
			{
				$userId = (int)$userId;
				if ($userId > 0)
				{
					$userIds[$userId] ??= false;
				}
			}
		}

		return $userIds;
	}

	/**
	 * Keeps the active users of the portal; unlike PortalUserStateProvider::filterActive(), bots are not dropped.
	 *
	 * @param list<int> $userIds
	 * @return list<int> active users in the order of the input
	 */
	public function filterActive(array $userIds): array
	{
		$activeUserIds = [];
		foreach (array_chunk(array_unique($userIds), self::ACTIVITY_CHUNK_SIZE) as $chunk)
		{
			$rows = UserTable::getList([
				'select' => ['ID'],
				'filter' => [
					'=ACTIVE' => 'Y',
					'=ID' => $chunk,
				],
			]);
			while ($row = $rows->fetch())
			{
				$activeUserIds[(int)$row['ID']] = true;
			}
		}

		return array_values(array_filter(
			$userIds,
			static fn(int $userId): bool => isset($activeUserIds[$userId]),
		));
	}
}
