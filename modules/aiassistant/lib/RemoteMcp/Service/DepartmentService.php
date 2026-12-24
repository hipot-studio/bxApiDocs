<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\HumanResources\Compatibility\Utils\DepartmentBackwardAccessCode;
use Bitrix\HumanResources\Enum\DepthLevel;
use Bitrix\HumanResources\Public\Service;
use Bitrix\HumanResources\Service\Container as HRContainer;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\Main\Loader;
use CUser;

/**
 * Service for working with Bitrix24 Intranet departments
 * 
 * Integrates with Bitrix24 Intranet API to provide department-related functionality
 * for MCP authorization sharing
 */
class DepartmentService
{
	/**
	 * Get user's department IDs from Bitrix24 Intranet
	 * 
	 * @param int $userId User ID
	 * @return array Array of department IDs
	 */
	public function getUserDepartmentIds(int $userId): array
	{
		if (!Loader::includeModule('intranet'))
		{
			return [];
		}

		$user = CUser::GetByID($userId)->Fetch();
		if (!$user || empty($user['UF_DEPARTMENT']))
		{
			return [];
		}

		$departments = $user['UF_DEPARTMENT'];
		if (!is_array($departments))
		{
			$departments = [$departments];
		}

		return array_filter(
			array_map('intval', $departments),
			fn($id) => $id > 0
		);
	}

	/**
	 * Get department ID with all descendant department IDs
	 *
	 * @param int $departmentId Parent department ID
	 * @return array Array of department IDs (parent + all descendants)
	 */
	public function getDepartmentWithDescendants(int $departmentId): array
	{
		return $this->getDepartmentsWithDescendants([$departmentId]);
	}

	/**
	 * Get department IDs with all descendant department IDs in one batch query.
	 *
	 * @param array $departmentIds Parent department IDs
	 * @return array Array of unique department IDs (parents + all descendants)
	 */
	public function getDepartmentsWithDescendants(array $departmentIds): array
	{
		$departmentIds = array_values(array_unique(array_filter(
			array_map('intval', $departmentIds),
			static fn(int $id) => $id > 0,
		)));

		if (empty($departmentIds))
		{
			return [];
		}

		if (!Loader::includeModule('humanresources'))
		{
			return $departmentIds;
		}

		$nodeRepository = HRContainer::getNodeRepository();
		$accessCodes = array_map(
			static fn(int $departmentId) => DepartmentBackwardAccessCode::makeById($departmentId),
			$departmentIds,
		);

		$parentNodes = $nodeRepository->findAllByAccessCodes($accessCodes);
		if ($parentNodes->empty())
		{
			return $departmentIds;
		}

		$childNodes = $nodeRepository->getChildOfNodeCollection($parentNodes, DepthLevel::FULL);

		$resultMap = array_fill_keys($departmentIds, true);
		foreach ($childNodes as $node)
		{
			$childId = DepartmentBackwardAccessCode::extractIdFromCode($node->accessCode);
			if ($childId !== null)
			{
				$resultMap[(int)$childId] = true;
			}
		}

		return array_keys($resultMap);
	}

	/**
	 * Get globally active legacy department IDs using one Human Resources batch lookup.
	 *
	 * Input is normalized to unique positive integers while preserving order. If the
	 * Human Resources module is unavailable or the lookup fails, normalized input IDs
	 * are returned unchanged so sharing remains available.
	 *
	 * @param array $departmentIds Legacy department IDs.
	 * @return int[] Normalized globally active legacy department IDs.
	 */
	public function getExistingActiveDepartmentIds(array $departmentIds): array
	{
		$departmentIds = $this->normalizeDepartmentIds($departmentIds);

		if (empty($departmentIds))
		{
			return [];
		}

		try
		{
			if (!$this->isHumanResourcesAvailable())
			{
				return $departmentIds;
			}

			$existingDepartmentIds = $this->resolveExistingActiveDepartmentIds($departmentIds);
		}
		catch (\Throwable)
		{
			return $departmentIds;
		}

		$existingDepartmentIdMap = array_fill_keys($existingDepartmentIds, true);

		return array_values(array_filter(
			$departmentIds,
			static fn(int $departmentId): bool => isset($existingDepartmentIdMap[$departmentId]),
		));
	}

	protected function isHumanResourcesAvailable(): bool
	{
		return Loader::includeModule('humanresources');
	}

	protected function resolveExistingActiveDepartmentIds(array $departmentIds): array
	{
		$accessCodes = array_map(
			static fn(int $departmentId) => DepartmentBackwardAccessCode::makeById($departmentId),
			$departmentIds,
		);
		$nodes = Service\Container::getNodeService()->findAllByAccessCodes(
			accessCodes: $accessCodes,
			nodeTypes: [NodeEntityType::DEPARTMENT],
		);

		$existingDepartmentIdMap = [];
		foreach ($nodes as $node)
		{
			$departmentId = DepartmentBackwardAccessCode::extractIdFromCode($node->accessCode);
			if ($departmentId !== null)
			{
				$existingDepartmentIdMap[$departmentId] = true;
			}
		}

		return array_keys($existingDepartmentIdMap);
	}

	protected function normalizeDepartmentIds(array $departmentIds): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $departmentIds),
			static fn(int $id) => $id > 0,
		)));
	}
}
