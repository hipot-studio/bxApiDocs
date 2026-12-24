<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\SimpleReasoning;

use Bitrix\Im\V2\Message;
use Bitrix\Main\DI\ServiceLocator;

/**
 * ALG-01: the only implementation of "how far a reasoning plan has got", shared by the server-side
 * fold and mirrored by both client platforms, so the sequence of phrases stays identical everywhere.
 * The plan is finite: looping the show after its last position belongs to the show, not here.
 */
class ReasoningPlanPosition
{
	// ALG-01: normative boundary in seconds, duplicated verbatim by both client platforms.
	public const STALE_PLAN_LIMIT = 900;

	/** An absent, malformed or step-less value is "no plan": nothing to fold and nothing to drop. */
	public function readFromMessage(Message $message): array
	{
		$params = $message->getParams();
		if (!$params->isSet(ReasoningPlanLifecycle::PLAN_PARAM))
		{
			return [];
		}

		$plan = $params->get(ReasoningPlanLifecycle::PLAN_PARAM)->getValue();
		if (!is_array($plan) || !is_int($plan[ReasoningPlanBuilder::STARTED_AT_KEY] ?? null))
		{
			return [];
		}

		$steps = $plan[ReasoningPlanBuilder::STEPS_KEY] ?? null;

		return is_array($steps) && $steps !== [] ? $plan : [];
	}

	/**
	 * Positions fully passed by $atSeconds: an offset counts as passed once the elapsed time reaches
	 * it. The first position has offset zero, so only a clock behind the reference point yields zero.
	 */
	public function position(array $plan, int $atSeconds): int
	{
		$elapsed = $atSeconds - $this->getStartedAt($plan);
		if ($elapsed < 0)
		{
			return 0;
		}

		$passed = 0;
		foreach ($this->getSteps($plan) as $step)
		{
			if ((int)($step[ReasoningPlanBuilder::STEP_OFFSET_KEY] ?? 0) > $elapsed)
			{
				break;
			}

			$passed++;
		}

		return $passed;
	}

	/**
	 * Phrases of the first pass up to $position followed by the agent history. The show loops the
	 * finite plan, so a fold built from a single pass never repeats a phrase. The caller supplies
	 * the number of history entries originating from the plan, so this does not depend on localized
	 * text being identical between the request and the callback.
	 *
	 * @return string[]
	 */
	public function foldTexts(array $plan, int $position, array $history = [], ?int $planHistoryItems = null): array
	{
		$builder = $this->getReasoningPlanBuilder();
		$texts = [];
		foreach (array_slice($this->getSteps($plan), 0, max(0, $position)) as $step)
		{
			$text = is_array($step) ? $builder->resolveStepText($step) : '';
			if ($text !== '')
			{
				$texts[] = $text;
			}
		}

		$planHistoryItems = $planHistoryItems === null
			? $this->countCommonPrefix($texts, $history)
			: max(0, min($planHistoryItems, count($history)));

		return [
			...$texts,
			...array_slice($history, $planHistoryItems),
		];
	}

	private function countCommonPrefix(array $texts, array $history): int
	{
		$commonPrefixLength = 0;
		$commonPrefixLimit = min(count($texts), count($history));
		while (
			$commonPrefixLength < $commonPrefixLimit
			&& $texts[$commonPrefixLength] === $history[$commonPrefixLength]
		)
		{
			$commonPrefixLength++;
		}

		return $commonPrefixLength;
	}

	/**
	 * Safety net implemented for the clients: a plan older than the boundary is not played at all.
	 * The server fold does not use it.
	 */
	public function isStale(array $plan, int $atSeconds): bool
	{
		return ($atSeconds - $this->getStartedAt($plan)) > self::STALE_PLAN_LIMIT;
	}

	public function countSteps(array $plan): int
	{
		return count($this->getSteps($plan));
	}

	private function getSteps(array $plan): array
	{
		$steps = $plan[ReasoningPlanBuilder::STEPS_KEY] ?? null;

		return is_array($steps) ? $steps : [];
	}

	private function getStartedAt(array $plan): int
	{
		return (int)($plan[ReasoningPlanBuilder::STARTED_AT_KEY] ?? 0);
	}

	private function getReasoningPlanBuilder(): ReasoningPlanBuilder
	{
		return ServiceLocator::getInstance()->get(ReasoningPlanBuilder::class);
	}
}
