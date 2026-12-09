<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\HumanResources\Structure;

/**
 * A node of the company structure as the rest of the module sees it: no object of humanresources leaves
 * the integration layer.
 */
final class StructureNode
{
	public function __construct(
		public readonly int $id,
		public readonly string $name,
	)
	{
	}
}
