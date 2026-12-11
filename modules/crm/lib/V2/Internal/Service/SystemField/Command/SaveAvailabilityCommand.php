<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Command;

use Bitrix\Crm\V2\Public\EntityType;

/**
 * Makes $accessCodes the whole set of addressees of one system field: whoever is not in the set stops
 * seeing the field, and an addressee already there keeps the rule it has.
 *
 * A `null` $categoryId addresses the level "all pipelines" - the one pipelines created later inherit;
 * a pipeline of its own is addressed by its identifier.
 *
 * $fieldName is a name of any layer CRM speaks: the handler brings it to the canonical one through the
 * guard ({@see \Bitrix\Crm\V2\Internal\Service\SystemField\SystemFieldGuard}), so a surface does not
 * have to know which dictionary its name comes from.
 *
 * **An empty set of access codes is a reset and not "available to everyone"** - see
 * {@see \Bitrix\Crm\V2\Internal\Service\SystemField\Handler\SaveAvailabilityCommandHandler}.
 *
 * The level is the whole setting of the field, not the part of it the pipelines without a record of their own
 * inherit: writing it takes off the records the pipelines of the entity type hold for the field, so every
 * pipeline follows what was written. A pipeline written by its identifier touches nothing but itself. An entity
 * type without the level ({@see \Bitrix\Crm\V2\Internal\Entity\SystemField\AvailabilityLevel}) knows only
 * the second kind of write.
 *
 * The permission axis is not part of the command: the first iteration has one - viewing - and the
 * handler puts it in.
 *
 * @internal
 */
final readonly class SaveAvailabilityCommand
{
	/**
	 * @param string[] $accessCodes access codes of the platform that may see the field
	 */
	public function __construct(
		public EntityType $entityType,
		public ?int $categoryId,
		public string $fieldName,
		public array $accessCodes,
	)
	{
	}
}
