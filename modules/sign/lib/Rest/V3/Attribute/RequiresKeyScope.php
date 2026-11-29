<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Attribute;

/**
 * A scope the key must hold on top of the scope of the method path.
 *
 * The scopes of the controller class, its parents and the action are required together.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class RequiresKeyScope
{
	public function __construct(
		public readonly string $scope,
	)
	{
		if (trim($scope) === '')
		{
			throw new \InvalidArgumentException('A required key scope must not be empty');
		}
	}
}
