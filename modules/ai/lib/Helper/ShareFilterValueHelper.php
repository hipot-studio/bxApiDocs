<?php declare(strict_types=1);

namespace Bitrix\AI\Helper;

use Bitrix\Main\UI\EntitySelector\Converter;

/**
 * Splits values of the "shared with" grid filter field into user ids and access codes.
 */
final class ShareFilterValueHelper
{
	private const ENTITY_USER = 'user';
	private const ENTITY_META_USER = 'meta-user';
	private const ENTITY_DEPARTMENT = 'department';
	private const ENTITY_PROJECT = 'project';
	private const ALL_USERS = 'all-users';
	/** The "all employees" item travels among users as 0. */
	private const ALL_USERS_ID = 0;

	/**
	 * @param array $values Typed values '["entity","id"]' or bare ids of saved presets.
	 * @return array{users: list<int>, accessCodes: list<string>}
	 */
	public function parse(array $values): array
	{
		$users = [];
		$accessCodes = [];

		foreach ($values as $value)
		{
			$typed = is_string($value) ? json_decode($value, true) : null;
			if (is_array($typed))
			{
				$this->parseTyped($typed, $users, $accessCodes);

				continue;
			}

			// Saved presets keep bare ids without an entity type, they always meant a user.
			if ($value === self::ALL_USERS)
			{
				$users[] = self::ALL_USERS_ID;

				continue;
			}

			$userId = $this->toPositiveInt($value);
			if ($userId !== null)
			{
				$users[] = $userId;
			}
		}

		return [
			'users' => array_values(array_unique($users)),
			'accessCodes' => array_values(array_unique($accessCodes)),
		];
	}

	private function parseTyped(array $typed, array &$users, array &$accessCodes): void
	{
		if (count($typed) !== 2 || !array_is_list($typed))
		{
			return;
		}

		[$entityId, $id] = $typed;
		if (!is_string($entityId) || (!is_string($id) && !is_int($id)))
		{
			return;
		}

		switch ($entityId)
		{
			case self::ENTITY_USER:
				$userId = $this->toPositiveInt($id);
				if ($userId !== null)
				{
					$users[] = $userId;
				}
				break;

			case self::ENTITY_META_USER:
				if ($id === self::ALL_USERS)
				{
					$users[] = self::ALL_USERS_ID;
				}
				break;

			case self::ENTITY_DEPARTMENT:
			case self::ENTITY_PROJECT:
				array_push($accessCodes, ...Converter::convertToFinderCodes([[$entityId, (string)$id]]));
				break;
		}
	}

	private function toPositiveInt(mixed $value): ?int
	{
		if (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1)
		{
			$value = (int)$value;
		}

		return is_int($value) && $value > 0 ? $value : null;
	}
}
