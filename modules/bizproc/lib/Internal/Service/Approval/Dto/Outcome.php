<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Dto;

/**
 * What the rules decided for one task, and which rule of which set decided it: the journal, the message
 * to the employee and the mark in the process list all name the rule that acted.
 *
 * MANUAL is the outcome that says "leave this one to me": the run stops on it and the task is left
 * untouched, which is why it is an outcome and not the absence of one.
 */
final class Outcome
{
	public const APPROVE = 'APPROVE';
	public const REJECT = 'REJECT';
	public const MANUAL = 'MANUAL';

	public const VERDICTS = [self::APPROVE, self::REJECT, self::MANUAL];

	public function __construct(
		public readonly string $verdict,
		public readonly int $setId,
		public readonly int $ruleId,
	)
	{
	}

	public function isManual(): bool
	{
		return $this->verdict === self::MANUAL;
	}
}
