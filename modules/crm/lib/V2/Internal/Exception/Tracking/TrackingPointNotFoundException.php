<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Exception\Tracking;

use RuntimeException;

/**
 * The point of tracking with the ID is missing or out of the list the user sees: both look the same to the caller.
 *
 * @internal
 */
final class TrackingPointNotFoundException extends RuntimeException
{
	public function __construct(
		public readonly int $id,
	)
	{
		parent::__construct(sprintf('Tracking point `%d` was not found.', $id));
	}
}
