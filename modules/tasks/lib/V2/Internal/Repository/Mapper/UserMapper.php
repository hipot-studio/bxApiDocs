<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository\Mapper;

use Bitrix\Main\EO_User;
use Bitrix\Tasks\Integration\Extranet;
use Bitrix\Tasks\V2\Internal\Entity\UserCollection;
use Bitrix\Tasks\V2\Internal\Service\NameService;
use Bitrix\Tasks\V2\Internal\Service\PhotoService;
use Bitrix\Tasks\V2\Internal\Entity;

class UserMapper
{
	public function __construct(
		private readonly PhotoService $photoService,
		private readonly NameService $nameService,
	)
	{

	}

	public function mapToCollection(
		array $users,
		?Entity\FileCollection $files = null,
	): Entity\UserCollection
	{
		$result = [];

		foreach ($users as $user)
		{
			$userId = (int)$user['ID'];
			$personalPhoto = !empty($user['PERSONAL_PHOTO']) ? $files?->findOneById((int)$user['PERSONAL_PHOTO']) : null;
			$gender = $user['PERSONAL_GENDER'] ?? '';
			$email = is_string($user['EMAIL'] ?? null) ? $user['EMAIL'] : null;

			$result[] = new Entity\User(
				id: $userId,
				isDeleted: false,
				name: $this->nameService->format($user),
				type: $this->getUserType($user),
				image: $personalPhoto ? $this->photoService->resize($personalPhoto) : null,
				gender: Entity\User\Gender::tryFrom($gender) ?? Entity\User\Gender::Male,
				email: $email,
				lastName: is_string($user['LAST_NAME'] ?? null) ? $user['LAST_NAME'] : null,
			);
		}

		return new UserCollection(...$result);
	}

	private function getUserType(array $user): Entity\User\Type
	{
		$userId = (int)$user['ID'];
		$hasDepartmentField = isset($user['UF_DEPARTMENT']) && is_array($user['UF_DEPARTMENT']);

		if ($hasDepartmentField)
		{
			$isExtranet = empty($user['UF_DEPARTMENT']);
		}
		else
		{
			$isExtranet = Extranet\User::isExtranet($userId);
		}

		$isCollaber = $isExtranet && Extranet\User::isCollaber($userId);

		if ($isCollaber)
		{
			return Entity\User\Type::Collaber;
		}

		return $isExtranet ? Entity\User\Type::Extranet : Entity\User\Type::Employee;
	}

	public function mapToEntity(?EO_User $userObject): ?Entity\User
	{
		if ($userObject === null)
		{
			return null;
		}

		return new Entity\User(
			id: $userObject->getId(),
			isDeleted: false,
			name: $userObject->getName(),
			type: $this->getUserType($userObject->getId()),
			gender: Entity\User\Gender::tryFrom($userObject->getPersonalGender()) ?? Entity\User\Gender::Male,
			email: $userObject->getEmail(),
			lastName: $userObject->getLastName(),
		);
	}

	public function mapNamesToArray(array $users): array
	{
		$result = [];
		if (empty($users))
		{
			return $result;
		}

		foreach ($users as $user)
		{
			$userId = (int)($user['ID'] ?? 0);
			if ($userId <= 0)
			{
				continue;
			}

			$result[$userId] = $this->nameService->format($user);
		}

		return $result;
	}
}
