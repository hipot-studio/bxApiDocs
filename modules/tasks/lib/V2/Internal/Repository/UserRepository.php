<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Main\Type\Collection;
use Bitrix\Main\UserTable;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Entity\UserCollection;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\UserMapper;
use CGroup;

class UserRepository implements UserRepositoryInterface
{
	public function __construct(
		private readonly FileRepositoryInterface $fileRepository,
		private readonly UserMapper $userMapper,
	)
	{
	}

	public function getByIds(array $userIds): Entity\UserCollection
	{
		return $this->getByIdsInternal($userIds);
	}

	public function getActiveByIds(array $userIds): Entity\UserCollection
	{
		return $this->getByIdsInternal($userIds, true);
	}

	public function getTimeZoneId(int $userId): ?string
	{
		$timeZone = UserTable::query()
			->setSelect(['TIME_ZONE'])
			->where('ID', $userId)
			->where('ACTIVE', 'Y')
			->fetch()['TIME_ZONE'] ?? null
		;

		return is_string($timeZone) && $timeZone !== '' ? $timeZone : null;
	}

	private function getByIdsInternal(array $userIds, bool $activeOnly = false): Entity\UserCollection
	{
		if (empty($userIds))
		{
			return new UserCollection();
		}

		Collection::normalizeArrayValuesByInt($userIds, false);

		if (empty($userIds))
		{
			return new UserCollection();
		}

		$select = [
			'ID',
			'PERSONAL_PHOTO',
			'NAME',
			'LAST_NAME',
			'SECOND_NAME',
			'EXTERNAL_AUTH_ID',
			'UF_DEPARTMENT',
			'PERSONAL_GENDER',
			'EMAIL',
			'LOGIN',
		];

		$query = UserTable::query()
			->setSelect($select)
			->whereIn('ID', $userIds)
		;
		if ($activeOnly)
		{
			$query->where('ACTIVE', 'Y');
		}

		$users = $query->fetchAll();

		$fileIds = array_column($users, 'PERSONAL_PHOTO');

		Collection::normalizeArrayValuesByInt($fileIds, false);

		$files = $this->fileRepository->getByIds($fileIds);

		return $this->userMapper->mapToCollection($users, $files);
	}

	public function getNamesByIds(array $userIds): array
	{
		$result = [];

		if (empty($userIds))
		{
			return $result;
		}

		Collection::normalizeArrayValuesByInt($userIds, false);

		if (empty($userIds))
		{
			return $result;
		}

		$select = [
			'ID',
			'NAME',
			'LAST_NAME',
			'SECOND_NAME',
		];

		$users = UserTable::query()
			->setSelect($select)
			->whereIn('ID', $userIds)
			->exec()
			->fetchAll()
		;

		return $this->userMapper->mapNamesToArray($users);
	}

	public function getAdmins(): Entity\UserCollection
	{
		$adminIds = CGroup::GetGroupUser(1);
		Collection::normalizeArrayValuesByInt($adminIds, false);

		return $this->userMapper->mapToCollection(
			array_map(static fn(int $adminId): array => ['ID' => $adminId], $adminIds),
		);
	}

	public function isExists(int $userId): bool
	{
		if ($userId < 1)
		{
			return false;
		}

		$result = UserTable::query()
			->setSelect(['ID'])
			->where('ID', $userId)
			->setLimit(1)
			->fetch();

		return $result !== false;
	}
}
