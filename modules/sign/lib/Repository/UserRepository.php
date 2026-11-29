<?php

namespace Bitrix\Sign\Repository;

use Bitrix\Main\EO_User;
use Bitrix\Main\UserTable;
use Bitrix\Sign\Item\User;
use Bitrix\Sign\Item\UserCollection;

class UserRepository
{
	private const PROFILE_FIELDS = [
		'ID',
		'NAME',
		'LAST_NAME',
		'SECOND_NAME',
		'WORK_POSITION',
		'PERSONAL_PHOTO',
	];

	private const IDS_PER_QUERY = 300;

	private const SELECTED_FIELDS = [
		'ID',
		'NAME',
		'LAST_NAME',
		'SECOND_NAME',
		'WORK_POSITION',
		'PERSONAL_PHOTO',
		'NOTIFICATION_LANGUAGE_ID',
		'ACTIVE',
	];

	public function getById(int $userId): ?User
	{
		$model = UserTable::query()
			->setSelect(self::SELECTED_FIELDS)
			->where('ID', $userId)
			->fetchObject()
		;

		return ($model !== null) ? $this->extractItemFromModel($model) : null;
	}

	private function extractItemFromModel(EO_User $model): User
	{
		return new User(
			id: $model->getId(),
			name: $model->getName(),
			lastName: $model->getLastName(),
			secondName: $model->getSecondName(),
			personalPhotoId: $model->getPersonalPhoto(),
			notificationLanguageId: $model->getNotificationLanguageId(),
			isActive: $model->getActive(),
			workPosition: $model->getWorkPosition(),
		);
	}

	/**
	 * @param list<int> $ids
	 *
	 * @return UserCollection
	 */
	public function getByIds(array $ids): UserCollection
	{
		if (empty($ids))
		{
			return new UserCollection();
		}

		$models = UserTable::query()
			->setSelect(self::SELECTED_FIELDS)
			->whereIn('ID', $ids)
			->fetchCollection()
		;

		$items = new UserCollection();
		foreach ($models as $model)
		{
			$items->add($this->extractItemFromModel($model));
		}

		return $items;
	}

	/**
	 * Names, positions and photos of the given users, without the rest of their records.
	 *
	 * @param list<int> $ids
	 */
	public function listProfilesByIds(array $ids): UserCollection
	{
		$ids = array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn(int $id): bool => $id > 0,
		)));

		$users = new UserCollection();
		foreach (array_chunk($ids, self::IDS_PER_QUERY) as $chunk)
		{
			$rows = UserTable::query()
				->setSelect(self::PROFILE_FIELDS)
				->whereIn('ID', $chunk)
				->fetchAll()
			;

			foreach ($rows as $row)
			{
				$users->add(new User(
					id: (int)$row['ID'],
					name: $row['NAME'],
					lastName: $row['LAST_NAME'],
					secondName: $row['SECOND_NAME'],
					personalPhotoId: $row['PERSONAL_PHOTO'] !== null ? (int)$row['PERSONAL_PHOTO'] : null,
					workPosition: $row['WORK_POSITION'],
				));
			}
		}

		return $users;
	}
}
