<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\SimpleReasoning;

use Bitrix\AiAssistant\Core\Enum\AiClientStatusMessage;

/**
 * Builds the reasoning plan of a simple-mode turn once, at its start: every phrase of the pool gets
 * a cumulative offset, so clients and the server fold read one sequence and nobody re-rolls it.
 */
class ReasoningPlanBuilder
{
	public const POOL_GROUP = 'SimpleReasoning';

	public const STARTED_AT_KEY = 'startedAt';
	public const STEPS_KEY = 'steps';
	public const STEP_CODE_KEY = 'code';
	public const STEP_OFFSET_KEY = 'offset';

	private const MIN_INTERVAL_SECONDS = 3;
	private const MAX_INTERVAL_SECONDS = 7;

	/**
	 * @param int $startedAt Reference point of the plan, server unix time of the placeholder.
	 * @return array Plan in the PLAN-01 shape, or an empty array when the pool holds no phrase.
	 */
	public function build(int $startedAt): array
	{
		$steps = [];
		$offset = 0;

		foreach (AiClientStatusMessage::getValuesByGroup(self::POOL_GROUP) as $index => $code)
		{
			// The first position starts right away; the rest are spaced by a server-rolled interval.
			if ($index > 0)
			{
				$offset += random_int(self::MIN_INTERVAL_SECONDS, self::MAX_INTERVAL_SECONDS);
			}

			$steps[] = [
				self::STEP_CODE_KEY => $code,
				self::STEP_OFFSET_KEY => $offset,
			];
		}

		if ($steps === [])
		{
			return [];
		}

		return [
			self::STARTED_AT_KEY => $startedAt,
			self::STEPS_KEY => $steps,
		];
	}

	public function resolveStepText(array $step): string
	{
		$code = $step[self::STEP_CODE_KEY] ?? null;
		if (!is_string($code))
		{
			return '';
		}

		return AiClientStatusMessage::tryFrom($code)?->getValue() ?? '';
	}
}
