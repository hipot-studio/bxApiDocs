<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Trigger\Schedule;

/**
 * The answer of the spread start to a message: the start is admitted under a lease of its own or put off.
 */
final class ScheduleSpreadAdmission
{
	/**
	 * @param string|null $startingId the mark of the lease of the admitted start; null when the start is put off
	 * @param int $delay seconds to put the start off for; 0 when it is admitted
	 */
	private function __construct(
		public readonly ?string $startingId,
		public readonly int $delay,
	)
	{
	}

	public static function admitted(string $startingId): self
	{
		return new self($startingId, 0);
	}

	public static function putOff(int $delay): self
	{
		return new self(null, $delay);
	}
}
