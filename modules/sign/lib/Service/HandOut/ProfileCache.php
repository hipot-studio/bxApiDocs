<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Main\UserTable;
use Bitrix\Sign\Service\Cache\Memory\Sign\UserCache;
use Bitrix\Sign\Service\Providers\ProfileProvider;

/**
 * The rows of `b_user` a hand-out reads, taken for the people of one step in one query.
 *
 * Every legal field of a recipient falls back to the profile field behind it, and the fallback reads the
 * whole row of the employee: the eligibility of one recipient asks for three such fields, and the values
 * of the copy of that recipient ask for them again on every filling. The provider already answers out of
 * a cache when it is given one - outside the filling of the fields nobody gives it any.
 *
 * The legal half of such a field is not held here: it is read from the table of the user fields, one
 * query per field and per person, and the hand-out only asks for it where the answer is kept - the values
 * substituted into the copy. The name of a member is not one of those places: it is no column of
 * `b_sign_member` at all and is assembled from the row of the person on every read of a member.
 *
 * The cache belongs to whoever made it and goes away with them. An instance kept by the container
 * would grow over the passes of the agent and answer with profiles read minutes ago.
 */
final class ProfileCache
{
	/**
	 * What the fallbacks of a hand-out reach for: the name of the person, the position asked for by the
	 * eligibility of a recipient, and the gender the signing service declines the name by. Only a field
	 * named here may be answered out of the cache, so the list and the columns of the query are one.
	 */
	private const FIELDS = [
		'ID',
		'NAME',
		'SECOND_NAME',
		'LAST_NAME',
		'LOGIN',
		'PERSONAL_GENDER',
		'WORK_POSITION',
	];

	/** People one query about them may name: a hand-out is as often a department as one person. */
	private const CHUNK_SIZE = 300;

	private readonly UserCache $cache;

	/** @var array<int, true> */
	private array $loaded = [];

	public function __construct(private readonly ProfileProvider $profileProvider)
	{
		$this->cache = (new UserCache())->setCachedFields(self::FIELDS);
	}

	/**
	 * Reads the profiles that are not held yet and puts the cache back under the provider. A repeated
	 * call over the same people costs no query and is what a step does after every filling of the
	 * fields: the filling brings a cache of its own and leaves it behind the provider.
	 */
	public function warmUp(int ...$userIds): void
	{
		$missing = [];
		foreach ($userIds as $userId)
		{
			if ($userId > 0 && !isset($this->loaded[$userId]))
			{
				$missing[$userId] = $userId;
			}
		}

		if ($missing !== [])
		{
			$this->cache->setCache($this->readUsers(array_values($missing)));

			// a person the query did not find is remembered as read all the same: the provider falls
			// back to a read of its own for them, and asking the database again would answer the same
			$this->loaded += array_map(static fn(): bool => true, $missing);
		}

		$this->profileProvider->setCache($this->cache);
	}

	/**
	 * @param list<int> $userIds
	 *
	 * @return array<int, \Bitrix\Main\EO_User>
	 */
	private function readUsers(array $userIds): array
	{
		$usersById = [];
		foreach (array_chunk($userIds, self::CHUNK_SIZE) as $chunk)
		{
			$models = UserTable::query()
				->setSelect(self::FIELDS)
				->whereIn('ID', $chunk)
				->fetchCollection()
			;
			foreach ($models as $model)
			{
				$usersById[$model->getId()] = $model;
			}
		}

		return $usersById;
	}
}
