<?php

declare(strict_types=1);

namespace Bitrix\Rest\V3\Documentation;

use Bitrix\Main\SystemException;

/**
 * Two DTO classes get the same schema name, so one of them would be documented with the schema of the other.
 */
final class DtoSchemaNameCollisionException extends SystemException
{
	public function __construct(
		public readonly string $schemaName,
		public readonly string $registeredClass,
		public readonly string $collidingClass,
	)
	{
		parent::__construct(
			"REST V3 schema name \"{$schemaName}\" of DTO {$collidingClass} is already taken by DTO {$registeredClass}."
			. ' Rename one of the classes, move it to another namespace or give it a distinct #[TypeAlias].',
		);
	}
}
