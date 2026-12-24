<?php

namespace Bitrix\BIConnector\Superset\Dashboard\EmbeddedFilter;

use Bitrix\BIConnector\Access\Superset\CompanyStructureFullAccessPolicy;
use Bitrix\BIConnector\Integration\Superset\Model\Dashboard;
use Bitrix\BIConnector\Internal\Integration\HumanResources\DepartmentName;
use Bitrix\Main\Engine\CurrentUser as User;
use Bitrix\Main\Loader;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Type\MemberSubordinateRelationType;
use Bitrix\HumanResources\Service\Container as HrContainer;

class CurrentUser extends UrlFilter
{
	private const NONEXISTENT_USER_ID = 0;

	private User $user;
	private ?array $userDepartments = null;
	private static array $departmentUserIds = [];

	public function __construct(
		Dashboard $dashboard,
		?string $filterId = null,
		private readonly bool $isPublicLink = false,
	)
	{
		parent::__construct($dashboard, $filterId);

		$this->user = User::get();
	}

	public static function clearCache(): void
	{
		self::$departmentUserIds = [];
	}

	public static function getFilterType(): string
	{
		return 'filter_company_structure';
	}

	public function getFormatted(): string
	{
		$filters = $this->dashboard->getNativeFiltersConfig();
		if (empty($filters))
		{
			return '';
		}

		$filterConfig = current(array_filter($filters, fn ($filter) => isset($filter['id']) && $filter['id'] === $this->filterId));
		if (empty($filterConfig) || !is_array($filterConfig))
		{
			return '';
		}

		$defaultValues = $filterConfig['defaultDataMask']['filterState']['value'] ?? [];

		if (!isset($filterConfig['targets']) || !is_array($filterConfig['targets']))
		{
			return '';
		}

		$targetDataset = $filterConfig['targets'][0];
		if (empty($targetDataset) || !is_array($targetDataset))
		{
			return '';
		}

		$targetColumn = $targetDataset['column']['name'] ?? null;
		if (!$targetColumn)
		{
			return '';
		}

		$allowFullStructure = (($filterConfig['controlValues']['allowFullStructure'] ?? false) === true);
		$isFullStructure = $allowFullStructure
			|| (!$this->isPublicLink && CompanyStructureFullAccessPolicy::forUser((int)$this->user->getId()))
		;
		[$filterStateValues, $userIds] = $this->getValuesToApply($defaultValues, $isFullStructure);

		if (empty($filterStateValues))
		{
			$userIds = [$this->user->getId()];
			$filterStateValues = [
				[
					'id' => 'user_' . $this->user->getId(),
					'entityId' => 'user',
					'label' => "{$this->user->getFirstName()} {$this->user->getLastName()}",
				],
			];
		}
		elseif (empty($userIds))
		{
			$userIds = [self::NONEXISTENT_USER_ID];
		}

		$urlTemplateFilter = <<<FILTER
			#FILTER_ID#:(
				extraFormData:(
					filters:!((
						col:#COLUMN_ID#,
						op:IN,
						val:!(#USER_IDS#)
					))
				),
				filterState:(
					value:!(#FILTER_VALUES#)
				),
				id:#FILTER_ID#,
				ownState:()
			)
			FILTER;

		return strtr(
			$urlTemplateFilter,
			[
				'#FILTER_ID#' => $this->getCode(),
				'#COLUMN_ID#' => $targetColumn,
				'#USER_IDS#' => implode(',', array_unique($userIds)),
				'#FILTER_VALUES#' => $this->formatFilterValues($filterStateValues),
			]
		);
	}

	/** Rehydrate only the selectable org nodes that still reach exactly the requested scope. */
	public function resolveSelection(array $nodes, array $config): ?array
	{
		$selection = [];
		foreach ($nodes as $node)
		{
			$node = preg_match('/^[0-9]+$/D', (string)$node) === 1 ? 'user_' . $node : (string)$node;
			if (!preg_match('/^(user_|all_department_|only_users_department_)([1-9]\d*)$/D', $node, $match))
			{
				return null;
			}
			$selection[] = ['entityId' => $match[1] === 'user_' ? 'user' : 'department', 'id' => $node];
		}
		$full = ($config['controlValues']['allowFullStructure'] ?? false) === true
			|| CompanyStructureFullAccessPolicy::forUser((int)$this->user->getId());
		[$allowed, $userIds] = $this->getValuesToApply($selection, $full);
		if (!$userIds || array_column($allowed, 'id') !== array_column($selection, 'id'))
		{
			return null;
		}
		foreach ($allowed as &$item)
		{
			$id = (int)substr($item['id'], strrpos($item['id'], '_') + 1);
			if ($item['entityId'] === 'department')
			{
				$label = DepartmentName::get($id);
			}
			else
			{
				$user = \Bitrix\Main\UserTable::getRow([
					'select' => ['NAME', 'LAST_NAME', 'LOGIN'], 'filter' => ['=ID' => $id, '=ACTIVE' => 'Y'],
				]);
				$label = $user ? \CUser::FormatName(\CSite::GetNameFormat(false), $user) : null;
			}
			if (!$label)
			{
				return null;
			}
			$item['label'] = $label;
		}
		unset($item);

		return ['value' => array_values(array_unique($userIds)), 'state' => $allowed];
	}

	private function getValuesToApply(array $defaultValues, bool $allowFullStructure): array
	{
		if (!$defaultValues)
		{
			return [[], []];
		}

		if (!$this->isHumanResourcesAvailable())
		{
			return [[], []];
		}

		if ($allowFullStructure)
		{
			return $this->getFullStructureValuesToApply($defaultValues);
		}

		$currentUserDepartments = $this->getCurrentUserDepartments();
		$filterValues = [];
		$userIds = [];
		foreach ($defaultValues as $item)
		{
			if (!is_array($item) || !isset($item['id'], $item['entityId']))
			{
				continue;
			}

			$entityId = $item['entityId'];
			$id = $item['id'];

			if ($entityId === 'department' && preg_match('/^(?:only_users_department_|all_department_)(\d+)$/', $id, $matches))
			{
				$departmentId = (int)$matches[1];
				$withSubDeps = str_starts_with($id, 'all_department_');
				$availableDepartment = current(array_filter($currentUserDepartments, static fn ($availableDepartment) => $departmentId === $availableDepartment['id']));
				if ($availableDepartment)
				{
					$departmentUserIds = $this->getDepartmentUserIds($departmentId, $withSubDeps && $availableDepartment['subDepsAvailable']);
					foreach ($departmentUserIds as $userId)
					{
						$userIds[] = $userId;
					}

					if ($withSubDeps && $availableDepartment['subDepsAvailable'] === false)
					{
						$item['id'] = 'only_users_department_' . $departmentId;
						$item['label'] = HrContainer::getNodeService()->getNodeInformation($availableDepartment['id'])->name;
					}
					$filterValues[] = $item;
				}
			}
			elseif ($entityId === 'user' && preg_match('/^user_(\d+)$/', $id, $matches))
			{
				$userId = (int)$matches[1];
				if ($this->isUserAvailable((int)$this->user->getId(), $userId))
				{
					$userIds[] = $userId;
					$filterValues[] = $item;
				}
			}
		}

		return [
			$filterValues,
			$userIds,
		];
	}

	private function getFullStructureValuesToApply(array $defaultValues): array
	{
		$filterValues = [];
		$userIds = [];
		foreach ($defaultValues as $item)
		{
			if (!is_array($item) || !isset($item['id'], $item['entityId']))
			{
				continue;
			}

			$entityId = $item['entityId'];
			$id = $item['id'];

			$isDepartment = $entityId === 'department'
				&& preg_match('/^(?:only_users_department_|all_department_)(\d+)$/', $id, $matches)
			;
			if ($isDepartment)
			{
				$departmentId = (int)$matches[1];
				$withSubDeps = str_starts_with($id, 'all_department_');
				foreach ($this->getDepartmentUserIds($departmentId, $withSubDeps) as $userId)
				{
					$userIds[] = $userId;
				}
				$filterValues[] = $item;
			}
			elseif ($entityId === 'user' && preg_match('/^user_(\d+)$/', $id, $matches))
			{
				$userIds[] = (int)$matches[1];
				$filterValues[] = $item;
			}
		}

		return [
			$filterValues,
			$userIds,
		];
	}

	protected function isHumanResourcesAvailable(): bool
	{
		return Loader::includeModule('humanresources');
	}

	private function getCurrentUserDepartments(): array
	{
		if ($this->userDepartments !== null)
		{
			return $this->userDepartments;
		}

		$this->userDepartments = [];
		$userId = (int)$this->user->getId();

		if ($userId <= 0)
		{
			return $this->userDepartments;
		}

		$memberCollection = HrContainer::getNodeMemberRepository()->findAllByEntityIdAndEntityType(
			$userId,
			MemberEntityType::USER
		);

		$headRoleId = HrContainer::getRoleHelperService()->getHeadRoleId();

		foreach ($memberCollection as $member)
		{
			$departmentId = $member->nodeId;
			$userRoles = $member->roles ?? [];

			$isHead = $headRoleId && in_array($headRoleId, $userRoles, false);

			$this->userDepartments[] = [
				'id' => $departmentId,
				'subDepsAvailable' => $isHead,
			];
			if ($isHead)
			{
				$childNodes = HrContainer::getNodeService()->getNodeChildNodes($departmentId);
				foreach ($childNodes as $childNode)
				{
					$this->userDepartments[] = ['id' => $childNode->id, 'subDepsAvailable' => true];
				}
			}
		}

		return $this->userDepartments;
	}

	private function isUserAvailable(int $userId, int $employeeId): bool
	{
		if ($userId === $employeeId)
		{
			return true;
		}

		$userNodeMembers = HrContainer::getNodeMemberRepository()->findAllByEntityIdAndEntityType(
			$userId,
			MemberEntityType::USER,
		);
		$employeeNodeMembers = HrContainer::getNodeMemberRepository()->findAllByEntityIdAndEntityType(
			$employeeId,
			MemberEntityType::USER,
		);
		foreach ($userNodeMembers as $userNodeMember)
		{
			foreach ($employeeNodeMembers as $employeeNodeMember)
			{
				if (is_null($userNodeMember->id) || is_null($employeeNodeMember->id))
				{
					continue;
				}
				$relation = HrContainer::getNodeMemberService()->getMemberSubordination(
					$userNodeMember->id,
					$employeeNodeMember->id,
				);
				if ($relation === MemberSubordinateRelationType::RELATION_HIGHER || $relation === MemberSubordinateRelationType::RELATION_EQUAL)
				{
					return true;
				}
			}
		}

		return false;
	}

	private function getDepartmentUserIds(int $departmentId, bool $withAllChildNodes = false): array
	{
		if ($departmentId <= 0)
		{
			return [];
		}

		$cacheKey = $departmentId . ($withAllChildNodes ? ':all' : ':own');

		return self::$departmentUserIds[$cacheKey] ??= HrContainer::getNodeMemberService()
			->getAllEmployees($departmentId, $withAllChildNodes)
			->getEntityIds()
		;
	}

	private function formatFilterValues(array $filterValues): string
	{
		$formatted = [];

		foreach ($filterValues as $item)
		{
			$id = self::escapeRisonString((string)$item['id']);
			$entityId = self::escapeRisonString((string)$item['entityId']);
			$label = str_replace(' ', '+', self::escapeRisonString((string)($item['label'] ?? '')));

			$formatted[] = "(id:'{$id}',entityId:'{$entityId}',label:'{$label}')";
		}

		return implode(',', $formatted);
	}

	private static function escapeRisonString(string $value): string
	{
		return strtr($value, ['!' => '!!', "'" => "!'"]);
	}
}
