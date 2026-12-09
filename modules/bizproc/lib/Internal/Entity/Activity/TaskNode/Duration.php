<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * A positive time interval. Shared by the deadline, the new deadline of a reassignment and the
 * reminder offsets, so all three keep one wire shape of value plus unit.
 */
final readonly class Duration
{
	public function __construct(
		public int $value,
		public DurationType $type,
	) {}

	/**
	 * Length of the interval in seconds: the unit the scheduler and the task deadline are counted in.
	 */
	public function toSeconds(): int
	{
		return $this->value * match ($this->type)
		{
			DurationType::Second => 1,
			DurationType::Minute => 60,
			DurationType::Hour => 3600,
			DurationType::Day => 86400,
		};
	}

	public static function tryFrom(mixed $value, mixed $type): ?self
	{
		if (!is_numeric($value) || (int)$value <= 0)
		{
			return null;
		}

		$durationType = DurationType::tryFrom((string)$type);

		return $durationType === null ? null : new self((int)$value, $durationType);
	}
}
