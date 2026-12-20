<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\User;

use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;
use Bitrix\Vibecodeconnector\Internal\Entity\User\UserAttribute;
use Bitrix\Vibecodeconnector\Internal\Integration\Socialservices\NetworkService;
use Bitrix\Vibecodeconnector\Internal\Integration\Socialservices\PortalNetworkUserIds;
use Bitrix\Vibecodeconnector\Internal\Repository\User\UserAttributesRepository;

class UserAttributesResolver
{
	private ?int $integratorGroupId = null;

	public function __construct(
		private readonly UserAttributesRepository $userAttributesRepository = new UserAttributesRepository(),
		private readonly NetworkService $networkService = new NetworkService(),
	) {
	}

	/**
	 * @return array{isAdmin: bool, isIntegrator: bool}
	 */
	public function resolveForUser(int $userId): array
	{
		$groups = $this->getCurrentGroupIds($userId);

		return [
			'isAdmin' => $this->containsAdminGroup($groups),
			'isIntegrator' => $this->containsIntegratorGroup($groups),
		];
	}

	public function isAdminWithoutIntegrator(int $userId): bool
	{
		// Access checks need current memberships, even if the user groups were read earlier in this request.
		$memberships = \CUser::GetUserGroupEx($userId);
		$groups = [];
		while ($group = $memberships->fetch())
		{
			$groups[] = $group;
		}

		return $this->containsAdminGroup($groups) && !$this->containsIntegratorGroup($groups);
	}

	/**
	 * @param list<int> $userIds
	 * @return list<array{
	 *     userId: int,
	 *     isAdmin: bool,
	 *     isIntegrator: bool,
	 *     groupEventSequence: int,
	 *     networkUserId: ?string,
	 *     active: bool,
	 *     name: string,
	 *     lastName: string,
	 * }>
	 */
	public function getAttributesForUsers(array $userIds): array
	{
		$sequences = $this->getGroupEventSequences($userIds);
		$profiles = $this->getUserProfiles($userIds);
		$networkUserIds = [];
		if ($profiles !== [] && $this->networkService->isCloudPortal())
		{
			$networkUserIds = $this->getNetworkUserIds(array_keys($profiles));
		}

		$result = [];
		foreach ($userIds as $userId)
		{
			if (!isset($profiles[$userId]))
			{
				continue;
			}

			$attributes = $this->resolveForUser($userId);
			$networkUserId = $networkUserIds[$userId] ?? 0;

			$result[] = [
				'userId' => $userId,
				'isAdmin' => $attributes['isAdmin'],
				'isIntegrator' => $attributes['isIntegrator'],
				'groupEventSequence' => $sequences[$userId] ?? 0,
				'networkUserId' => $networkUserId > 0 ? (string)$networkUserId : null,
				'active' => $profiles[$userId]['active'],
				'name' => $profiles[$userId]['name'],
				'lastName' => $profiles[$userId]['lastName'],
			];
		}

		return $result;
	}

	/**
	 * @param list<int> $userIds
	 * @return array<int, int>
	 */
	protected function getGroupEventSequences(array $userIds): array
	{
		return array_map(
			static fn(mixed $value): int => (int)$value,
			$this->userAttributesRepository->getMany($userIds, UserAttribute::GroupEventSequence),
		);
	}

	/**
	 * @param list<int> $userIds
	 * @return array<int, array{active: bool, name: string, lastName: string}>
	 */
	protected function getUserProfiles(array $userIds): array
	{
		if ($userIds === [])
		{
			return [];
		}

		$rows = UserTable::query()
			->setSelect(['ID', 'ACTIVE', 'NAME', 'LAST_NAME'])
			->whereIn('ID', $userIds)
			->fetchAll()
		;

		$profiles = [];
		foreach ($rows as $row)
		{
			$profiles[(int)$row['ID']] = [
				'active' => $row['ACTIVE'] === 'Y',
				'name' => (string)($row['NAME'] ?? ''),
				'lastName' => (string)($row['LAST_NAME'] ?? ''),
			];
		}

		return $profiles;
	}

	/**
	 * @param list<int> $userIds
	 * @return array<int, int>
	 */
	protected function getNetworkUserIds(array $userIds): array
	{
		return (new PortalNetworkUserIds())->getByPortalUserIds($userIds);
	}

	protected function getCurrentGroupIds(int $userId): array
	{
		return \CUser::GetUserGroup($userId);
	}

	protected function getIntegratorGroupId(): int
	{
		if ($this->integratorGroupId === null)
		{
			$this->integratorGroupId = $this->resolveIntegratorGroupId();
		}

		return $this->integratorGroupId;
	}

	protected function resolveIntegratorGroupId(): int
	{
		return Loader::includeModule('bitrix24')
			? (int)\Bitrix\Bitrix24\Integrator::getIntegratorGroupId()
			: 0;
	}

	protected function containsAdminGroup(mixed $groups): bool
	{
		if (!is_array($groups))
		{
			return false;
		}

		foreach ($groups as $group)
		{
			$groupId = is_array($group) ? ($group['GROUP_ID'] ?? null) : $group;
			if ((int)$groupId === 1)
			{
				return true;
			}
		}

		return false;
	}

	protected function containsIntegratorGroup(mixed $groups): bool
	{
		if (!is_array($groups))
		{
			return false;
		}

		$groupCodes = array_column($groups, 'STRING_ID');
		if ($groupCodes !== [])
		{
			return in_array('INTEGRATOR', $groupCodes, true);
		}

		$integratorGroupId = $this->getIntegratorGroupId();
		if ($integratorGroupId <= 0)
		{
			return false;
		}

		foreach ($groups as $group)
		{
			$groupId = is_array($group) ? ($group['GROUP_ID'] ?? null) : $group;
			if ((int)$groupId === $integratorGroupId)
			{
				return true;
			}
		}

		return false;
	}
}
