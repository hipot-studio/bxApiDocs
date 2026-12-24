<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Integrations\HumanResources;

use Bitrix\HumanResources\Compatibility\Utils\DepartmentBackwardAccessCode;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;

class DepartmentService
{
	/**
	 * @param array $departmentIds
	 * @return array<int, string>
	 */
	public function getDepartmentNames(array $departmentIds): array
	{
		$departmentIds = $this->normalizeDepartmentIds($departmentIds);
		if (empty($departmentIds) || !$this->isHumanResourcesAvailable())
		{
			return [];
		}

		return $this->resolveDepartmentNames($departmentIds);
	}

	public function getDepartmentName(int $departmentId): ?string
	{
		if (!Loader::includeModule('humanresources'))
		{
			return null;
		}

		$ufDepartment = DepartmentBackwardAccessCode::makeById($departmentId);

		return ServiceLocator::getInstance()
			->get('humanresources.repository.node')
			->findAllByAccessCodes([$ufDepartment])
			->getFirst()
			?->name
		;
	}

	protected function isHumanResourcesAvailable(): bool
	{
		return Loader::includeModule('humanresources');
	}

	/**
	 * @param list<int> $departmentIds
	 * @return array<int, string>
	 */
	protected function resolveDepartmentNames(array $departmentIds): array
	{
		$accessCodes = array_map(
			static fn(int $departmentId) => DepartmentBackwardAccessCode::makeById($departmentId),
			$departmentIds,
		);

		$nodes = ServiceLocator::getInstance()
			->get('humanresources.repository.node')
			->findAllByAccessCodes($accessCodes)
		;

		$names = [];
		foreach ($nodes as $node)
		{
			$departmentId = DepartmentBackwardAccessCode::extractIdFromCode($node->accessCode);
			if ($departmentId !== null && $node->name !== null)
			{
				$names[$departmentId] = $node->name;
			}
		}

		return $names;
	}

	/**
	 * @param array $departmentIds
	 * @return list<int>
	 */
	private function normalizeDepartmentIds(array $departmentIds): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $departmentIds),
			static fn(int $departmentId): bool => $departmentId > 0,
		)));
	}
}
