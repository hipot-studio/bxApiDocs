<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Command;

use Bitrix\Crm\V2\Public\EntityType;

/**
 * Takes the availability setting off one system field: the rules of that address are removed and the
 * field becomes visible to everyone again. A row saying "available to everyone" is never written -
 * having no rows is what that state is.
 *
 * A `null` $categoryId addresses the level "all pipelines"; a pipeline of its own is addressed by its
 * identifier, and resetting one leaves the other alone - a pipeline reset back to inheriting is not
 * the same as the level being reset.
 *
 * A field that was never configured is a legal target: the answer is success with nothing deleted,
 * because a form is not obliged to know the state of the storage.
 *
 * @internal
 */
final readonly class ResetAvailabilityCommand
{
	public function __construct(
		public EntityType $entityType,
		public ?int $categoryId,
		public string $fieldName,
	)
	{
	}
}
