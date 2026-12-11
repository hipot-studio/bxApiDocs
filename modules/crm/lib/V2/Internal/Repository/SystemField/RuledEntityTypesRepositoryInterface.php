<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\SystemField;

/**
 * The part of the storage of the availability a surface of many entity types asks: which of them carry any
 * setting at all, in one query. It is apart from {@see AvailabilityRepositoryInterface} so that a storage
 * unable to answer in one query stays a storage: the service then asks it type by type.
 *
 * @internal
 */
interface RuledEntityTypesRepositoryInterface
{
	/**
	 * The entity types that have at least one rule, whatever pipeline and field it addresses.
	 *
	 * @return list<int>
	 */
	public function getEntityTypeIdsWithRules(): array;
}
