<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\SystemField;

use Bitrix\Crm\V2\Public\EntityType;

/**
 * Address of a setting of a system field: the entity type plus the canonical name of the field.
 *
 * The canonical name is the name of the modern (factory) dictionary; a name of any other layer is
 * brought to it by {@see \Bitrix\Crm\V2\Internal\Service\SystemField\FieldNameMap} first. A pipeline
 * is not part of the key: one field carries settings of several pipelines at once, so the pipeline
 * belongs to the record and not to the address of the field.
 *
 * Two keys are the same when both parts are the same. {@see self::__toString()} gives the same
 * equality as an array key, for callers that group records of many fields.
 *
 * @internal
 */
final readonly class SystemFieldKey
{
	public function __construct(
		public EntityType $entityType,
		public string $canonicalName,
	)
	{
	}

	public function equals(self $other): bool
	{
		return $this->entityType->getId() === $other->entityType->getId()
			&& $this->canonicalName === $other->canonicalName;
	}

	public function __toString(): string
	{
		return $this->entityType->getId() . ':' . $this->canonicalName;
	}
}
