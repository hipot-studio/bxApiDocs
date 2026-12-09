<?php

namespace Bitrix\StaffTrack\Internal\Integration\HumanResources;

use Bitrix\HumanResources\Builder\Structure\Filter\Column\EntityIdFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\Column\RoleFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\NodeMemberFilter;
use Bitrix\HumanResources\Builder\Structure\NodeMemberDataBuilder;
use Bitrix\HumanResources\Type\NodeMemberRole;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;

/**
 * The heads and deputy heads of departments among a set of people, read the way the structure answers it for
 * one person ({@see \Bitrix\StaffTrack\Integration\HumanResources\DepartmentAccess::isHeadOrDeputyOfDepartment()}):
 * an active membership in either role in any department, virtual users included.
 *
 * A failure of the structure reaches the caller: an empty answer would take a head for somebody who does not
 * see what the heads see.
 */
class CustodyRoleGateway
{
	private const CHUNK_SIZE = 500;

	/**
	 * @param int[] $userIds
	 * @return int[] those of the people who head or deputise a department, ascending
	 * @throws LoaderException without the structure module
	 */
	public function findHeadsAndDeputies(array $userIds): array
	{
		$userIds = IdNormalizer::normalize($userIds);
		if ($userIds === [])
		{
			return [];
		}

		Loader::requireModule('humanresources');

		$found = [];

		foreach (array_chunk($userIds, self::CHUNK_SIZE) as $chunk)
		{
			array_push($found, ...$this->loadHeadsAndDeputies($chunk));
		}

		$found = IdNormalizer::normalize($found);
		sort($found);

		return $found;
	}

	/**
	 * @param non-empty-list<int> $userIds
	 * @return int[]
	 */
	protected function loadHeadsAndDeputies(array $userIds): array
	{
		$rows = NodeMemberDataBuilder::createWithFilter(
			new NodeMemberFilter(
				entityIdFilter: EntityIdFilter::fromEntityIds($userIds),
				roleFilter: RoleFilter::fromRoles(NodeMemberRole::Head, NodeMemberRole::DeputyHead),
				withVirtualUsers: true,
			),
		)
			->prepareQuery()
			->setSelect(['ENTITY_ID'])
			->setDistinct()
			->fetchAll()
		;

		return array_map(static fn (array $row): int => (int)$row['ENTITY_ID'], $rows);
	}
}
