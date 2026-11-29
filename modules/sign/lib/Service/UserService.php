<?php

namespace Bitrix\Sign\Service;

use Bitrix\Sign\Item\User;
use Bitrix\Sign\Type\User\Gender;
use CSite;
use CUser;
use Bitrix\Main\UserTable;

class UserService
{
	/** People one query about them may name. */
	private const USER_CHUNK_SIZE = 300;

	public function getUserById(int $userId): ?User
	{
		return Container::instance()->getUserRepository()->getById($userId);
	}

	public function listByIds(array $userIds): \Bitrix\Sign\Item\UserCollection
	{
		return Container::instance()->getUserRepository()->getByIds($userIds);
	}

	public function getUserName(User $user): string
	{
		return CUser::FormatName(
			CSite::GetNameFormat(false),
			[
				'LOGIN' => '',
				'NAME' => $user->name,
				'LAST_NAME' => $user->lastName,
				'SECOND_NAME' => $user->secondName,
			],
			true, false
		);
	}

	/**
	 * Fixed order for the signing protocol: Last First Second, independent of portal name format.
	 */
	public function getFixedOrderFullName(User $user): string
	{
		$parts = array_map(
			static fn(?string $part): string => trim((string)$part),
			[
				$user->lastName,
				$user->name,
				$user->secondName,
			],
		);

		return implode(' ', array_filter($parts, static fn(string $part): bool => $part !== ''));
	}

	public function getUserAvatar(User $user): ?string
	{
		$fileTmp = \CFile::ResizeImageGet(
			$user->personalPhotoId,
			['width' => 42, 'height' => 42],
			BX_RESIZE_IMAGE_EXACT,
			false,
			false,
			true
		);

		if ($fileTmp !== null && isset($fileTmp['src']))
		{
			return $fileTmp['src'];
		}

		return null;
	}

	public function getUserLanguage(null|int $userId): null|string
	{
		if (!$userId)
		{
			return null;
		}

		$res = UserTable::query()
			->where('ID', $userId)
			->setSelect([
				'NOTIFICATION_LANGUAGE_ID',
			])
			->exec()
			->fetchObject()
		;

		return ($res)
			? $res->getNotificationLanguageId()
			: null
		;
	}

	/**
	 * @param int[] $userIds
	 * @return array
	 */
	public function getUserLanguagesMapByUserIds(array $userIds): array
	{
		if ($userIds === [])
		{
			return [];
		}

		$res = UserTable::query()
			->whereIn('ID', array_values($userIds))
			->setSelect([
				'ID',
				'NOTIFICATION_LANGUAGE_ID',
			])->exec()
			->fetchCollection()
			;

		$map = [];
		foreach ($res as $row)
		{
			$map[$row->getId()] = $row->getNotificationLanguageId() ?? null;
		}

		return $map;
	}

	public function getGender(int $userId): Gender
	{
		$profileGender = UserTable::getById($userId)?->fetchObject()?->getPersonalGender();
		return self::makeGender($profileGender);
	}

	/**
	 * The gender of many people in one query, for a caller that would otherwise ask per person: a
	 * document of a hand-out carries a member for every recipient of the operation, and the gender of
	 * each of them travels to the signing service in the same configuration.
	 *
	 * @param int[] $userIds
	 *
	 * @return array<int, Gender> by user identifier; a person that was not found is absent
	 */
	public function listGendersByIds(array $userIds): array
	{
		$userIds = array_values(array_unique(array_filter(
			array_map('intval', $userIds),
			static fn(int $userId): bool => $userId > 0,
		)));
		if ($userIds === [])
		{
			return [];
		}

		$genders = [];
		// a hand-out to a large department carries a member per employee of it, and the whole department
		// in one IN-list is a statement no index helps with
		foreach (array_chunk($userIds, self::USER_CHUNK_SIZE) as $chunk)
		{
			$rows = UserTable::query()
				->setSelect(['ID', 'PERSONAL_GENDER'])
				->whereIn('ID', $chunk)
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$genders[(int)$row['ID']] = self::makeGender($row['PERSONAL_GENDER'] ?? null);
			}
		}

		return $genders;
	}

	private static function makeGender(?string $profileGender): Gender
	{
		return match ($profileGender)
		{
			'M' => Gender::MALE,
			'F' => Gender::FEMALE,
			default => Gender::DEFAULT,
		};
	}

	public function getUserTimezoneOffsetRelativeToServer(int $userId, bool $forced = false): int
	{
		return \CTimeZone::GetOffset($userId, $forced);
	}
}
