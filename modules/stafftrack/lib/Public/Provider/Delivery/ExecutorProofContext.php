<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

final readonly class ExecutorProofContext
{
	private function __construct(
		public int $actorId,
		public int $visitId,
	)
	{
	}

	public static function forDeliveries(int $actorId, int $visitId): self
	{
		return new self($actorId, $visitId);
	}
}
