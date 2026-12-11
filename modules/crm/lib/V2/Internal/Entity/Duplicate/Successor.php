<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Duplicate;

/** A group's proposed successor, and the one signal that actually decided it. */
final class Successor
{
	public function __construct(
		public readonly int $entityId,
		public readonly SuccessorReason $reason,
	)
	{
	}
}

