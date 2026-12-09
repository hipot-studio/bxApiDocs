<?php

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Tasks\Util\Type;
use Bitrix\Tasks\Util\User;
use Bitrix\Tasks\Util\UserField;
use Bitrix\Tasks\V2\Internal\Entity\UserFieldSchemeCollection;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\UserFieldSchemeMapper;
use CUserTypeEntity;

class UserFieldSchemeRepository implements UserFieldSchemeRepositoryInterface
{
	public function __construct(
		private readonly UserFieldSchemeMapper $userFieldSchemeMapper,
		private readonly UserFieldSchemeOptionRepositoryInterface $userFieldSchemeOptionRepository,
	)
	{

	}

	public function getCollection(int $userId, string $entityCode): UserFieldSchemeCollection
	{
		$scheme = $this->getControllerClass($entityCode)::getScheme($entityCode, $userId);
		$scheme = $this->applyUserOption($scheme, $userId, $entityCode);

		return $this->userFieldSchemeMapper->mapToCollection($scheme);
	}

	public function hasMandatory(string $entityCode): bool
	{
		$fields = CUserTypeEntity::GetList([], ['ENTITY_ID' => $entityCode, 'MANDATORY' => 'Y']);

		return (bool)$fields->Fetch();
	}

	private function getControllerClass(string $entityCode): UserField
	{
		$className = UserField::getControllerClassByEntityCode($entityCode);

		return new $className();
	}

	private function applyUserOption(array $scheme, int $userId, string $entityCode): array
	{
		$optionName = $entityCode === 'TASKS_TASK'
			? 'tasks_component_ufp_state'
			: 'tc_' . mb_strtolower($entityCode) . '_ufp_st';
		$state = $this->getUserOptionState($optionName, $userId);

		if ($state === [])
		{
			return $scheme;
		}

		foreach ($scheme as $code => $field)
		{
			$scheme[$code]['TASKS_HIDDEN'] = $field['MANDATORY'] !== 'Y'
				&& ($state[$field['ID']]['D'] ?? true) === false;
		}

		uasort($scheme, static function (array $left, array $right) use ($state): int {
			$leftSort = $state[$left['ID']]['S'] ?? $left['SORT'];
			$rightSort = $state[$right['ID']]['S'] ?? $right['SORT'];

			return (int)$leftSort <=> (int)$rightSort;
		});

		return $scheme;
	}

	private function getUserOptionState(string $optionName, int $userId): array
	{
		$state = Type::unSerializeArray(
			$this->userFieldSchemeOptionRepository->get($optionName, $userId),
		);

		if ($state === [])
		{
			$state = Type::unSerializeArray(
				$this->userFieldSchemeOptionRepository->get($optionName, User::getAdminId()),
			);
		}

		return $state;
	}
}
