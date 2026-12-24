<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

/**
 * What a live run waits for at the moment of the read, whether a hit holds the lock of the run and when its state
 * was stored last.
 */
final class LiveState
{
	/**
	 * @param array<string, array{state: 'waiting', waitKind: string}> $activities activity name => what it waits for;
	 *     empty - nothing waits or the state of the run does not restore
	 * @param bool $isLocked a hit holds the lock of the run and the lock has not expired
	 * @param int|null $savedAt when the state of the run was stored last, unix time in whole seconds; null - unknown
	 */
	public function __construct(
		public readonly array $activities,
		public readonly bool $isLocked,
		public readonly ?int $savedAt = null,
	)
	{
	}
}
