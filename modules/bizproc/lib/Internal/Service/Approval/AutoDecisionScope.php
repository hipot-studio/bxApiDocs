<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval;

use Bitrix\Bizproc\Public\Service\Approval\AutoDecisionResolution;

/**
 * The area in which the automation decides a task for a performer with a verdict. A decision that reaches
 * the approval activity inside it, for the same task, performer and verdict, is the one the automation took.
 *
 * The decision is automatic only once its mark is written: until then the readers of the hit see it as the
 * pending decision of the area, and after a failed write it is the person's own.
 *
 * The area lives in the memory of the hit only and is never taken from a request, so neither a controller nor
 * REST can open it. Areas do not nest: the automation decides one performer at a time.
 */
final class AutoDecisionScope
{
	/** @var array{taskId: int, userId: int, status: int}|null */
	private static ?array $current = null;

	private static ?AutoDecisionResolution $resolution = null;

	private static ?bool $written = null;

	/**
	 * @param callable(): mixed $decide
	 * @return AutoDecisionResolution|null what the decision service answered inside the area, Automatic only
	 *         when the mark is written and Manual when it is not; null when the service was not asked at all
	 */
	public static function run(int $taskId, int $userId, int $status, callable $decide): ?AutoDecisionResolution
	{
		if (self::$current !== null)
		{
			throw new \LogicException('The area of an automatic decision is already open');
		}

		self::$current = ['taskId' => $taskId, 'userId' => $userId, 'status' => $status];
		self::$resolution = null;
		self::$written = null;

		try
		{
			$decide();

			if (self::$resolution === AutoDecisionResolution::Automatic && self::$written !== true)
			{
				return AutoDecisionResolution::Manual;
			}

			return self::$resolution;
		}
		finally
		{
			self::$current = null;
			self::$resolution = null;
			self::$written = null;
		}
	}

	public static function matches(int $taskId, int $userId, int $status): bool
	{
		return
			self::$current !== null
			&& self::$current['taskId'] === $taskId
			&& self::$current['userId'] === $userId
			&& self::$current['status'] === $status
		;
	}

	public static function record(AutoDecisionResolution $resolution): void
	{
		if (self::$current !== null)
		{
			self::$resolution = $resolution;
		}
	}

	public static function recordWritten(bool $written): void
	{
		if (self::$current !== null)
		{
			self::$written = $written;
		}
	}

	/**
	 * The decision of the area while it is automatic and its mark has not failed to be written.
	 *
	 * @return array{taskId: int, userId: int, status: int}|null
	 */
	public static function getPendingDecision(): ?array
	{
		if (
			self::$current === null
			|| self::$resolution !== AutoDecisionResolution::Automatic
			|| self::$written === false
		)
		{
			return null;
		}

		return self::$current;
	}
}
