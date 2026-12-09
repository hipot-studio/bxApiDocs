<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\StaffTrack\Provider\UserProvider;

/**
 * Cards of the people the section shows: the name written the way the portal writes it and the avatar.
 * Users read from UserTable and named by CUser::FormatName, as the user provider of the module does.
 */
class UserCards
{
	/**
	 * @param int[] $ids
	 * @return array<int, array{id: int, name: string, avatar: string}> user id => card; users that are gone
	 *     have no card
	 */
	public function get(array $ids): array
	{
		$ids = array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn (int $id): bool => $id > 0,
		)));
		if ($ids === [])
		{
			return [];
		}

		$cards = [];
		foreach (UserProvider::getInstance()->getUsers($ids) as $user)
		{
			$cards[$user->id] = [
				'id' => $user->id,
				'name' => $user->name,
				'avatar' => $user->avatar,
			];
		}

		return $cards;
	}
}
