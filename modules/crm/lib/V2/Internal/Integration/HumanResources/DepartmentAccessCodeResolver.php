<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\HumanResources;

use Bitrix\HumanResources\Config\Storage;
use Bitrix\HumanResources\Enum\NodeActiveFilter;
use Bitrix\HumanResources\Public\Service\Container;
use Bitrix\HumanResources\Public\Service\NodeService;
use Bitrix\Main\Loader;

/**
 * The company structure module as the settings of the system fields need it: how the addressees behind the
 * access codes are named - the departments of the intranet and the nodes of the new structure.
 *
 * The dependency is optional. A portal without the module answers nothing here, and an addressee left
 * unnamed keeps its code for a name.
 *
 * Nothing of the module leaves this class - a node answers with a name, a string, so that the rest of the
 * code keeps knowing only the codes the platform stores. The settings of the system fields reach the module
 * through this layer alone: the purge of a deleted node reads its codes through {@see DeletedNodeAccessCodes}.
 *
 * @internal
 */
final class DepartmentAccessCodeResolver
{
	/** An intranet department with or without its subdepartments - the codes the module reads as such. */
	private const INTRANET_DEPARTMENT_CODE_PATTERN = '/^DR?[0-9]+$/D';

	/**
	 * The names of the departments the intranet access codes address, for those a node of the module
	 * answers. A code nobody answers is simply absent from the result.
	 *
	 * Whether the portal is on the new structure is deliberately not asked: a name is not a code. The
	 * module keeps a node per intranet department from the moment it is installed, so it can name a
	 * department of a portal that has not moved yet - and on a portal that has moved it is the only one
	 * who still can.
	 *
	 * The codes are asked about in one query and their nodes in another, however many codes there are, because
	 * the caller names every addressee of a form at once. The module answers by the code that asked, so
	 * nothing here maps its answer back. A department is named whether it is active or not, as the lookup of
	 * a single code names it; the module keeps codes of this kind for the departments of the company
	 * structure alone, which is the structure the nodes are read from.
	 *
	 * @param string[] $intranetAccessCodes
	 * @return array<string, string> intranet access code => name of the department
	 */
	public function resolveDepartmentNames(array $intranetAccessCodes): array
	{
		// The module refuses the whole list over a single code that is not of its kinds.
		$codes = [];
		foreach ($intranetAccessCodes as $intranetAccessCode)
		{
			if (preg_match(self::INTRANET_DEPARTMENT_CODE_PATTERN, $intranetAccessCode) === 1)
			{
				$codes[$intranetAccessCode] = $intranetAccessCode;
			}
		}

		if ($codes === [] || !Loader::includeModule('humanresources'))
		{
			return [];
		}

		$nodeService = Container::getNodeService();
		if ($nodeService === null)
		{
			return [];
		}

		// humanresources before 15.09.2026 has no grouped lookup
		if (!method_exists($nodeService, 'getNodeIdsGroupedByAccessCode'))
		{
			return $this->resolveDepartmentNamesOneByOne($nodeService, $codes);
		}

		$nodeIdsByCode = $nodeService->getNodeIdsGroupedByAccessCode(array_values($codes));
		if ($nodeIdsByCode === [])
		{
			return [];
		}

		$namesByNodeId = [];
		$nodes = $nodeService->findAllByIds(
			nodeIds: array_values(array_unique(array_merge(...array_values($nodeIdsByCode)))),
			activeFilter: NodeActiveFilter::ALL,
		);
		foreach ($nodes as $node)
		{
			$namesByNodeId[(int)$node->id] = (string)$node->name;
		}

		$names = [];
		foreach ($codes as $code)
		{
			foreach ($nodeIdsByCode[$code] ?? [] as $nodeId)
			{
				$name = $namesByNodeId[$nodeId] ?? '';
				if ($name !== '')
				{
					$names[$code] = $name;

					break;
				}
			}
		}

		return $names;
	}

	/**
	 * A query per code - the lookup a module without the grouped one offers.
	 *
	 * @param string[] $codes
	 * @return array<string, string> intranet access code => name of the department
	 */
	private function resolveDepartmentNamesOneByOne(NodeService $nodeService, array $codes): array
	{
		$names = [];
		foreach ($codes as $code)
		{
			$name = (string)($nodeService->getByAccessCode($code)?->name ?? '');
			if ($name !== '')
			{
				$names[$code] = $name;
			}
		}

		return $names;
	}

	/**
	 * The names of the nodes of the new structure the access codes address, for those a node answers. A code
	 * nobody answers is simply absent from the result, and so is a node without a name.
	 *
	 * Asked only on a portal that has moved to the new structure - the portal the selector of addressees builds
	 * codes of nodes on. The nodes are asked for in one query however many codes there are, because the caller
	 * names every addressee of a form at once.
	 *
	 * @param array<string, int> $nodeIdByAccessCode access code => identifier of the node it addresses
	 * @return array<string, string> access code => name of the node
	 */
	public function resolveStructureNodeNames(array $nodeIdByAccessCode): array
	{
		if (
			$nodeIdByAccessCode === []
			|| !Loader::includeModule('humanresources')
			|| !Storage::instance()->isCompanyStructureConverted(false)
		)
		{
			return [];
		}

		$nodeService = Container::getNodeService();
		if ($nodeService === null)
		{
			return [];
		}

		$namesByNodeId = [];
		foreach ($nodeService->findAllByIds(array_values(array_unique($nodeIdByAccessCode))) as $node)
		{
			$namesByNodeId[(int)$node->id] = (string)$node->name;
		}

		$names = [];
		foreach ($nodeIdByAccessCode as $accessCode => $nodeId)
		{
			$name = $namesByNodeId[$nodeId] ?? '';
			if ($name !== '')
			{
				$names[$accessCode] = $name;
			}
		}

		return $names;
	}
}
