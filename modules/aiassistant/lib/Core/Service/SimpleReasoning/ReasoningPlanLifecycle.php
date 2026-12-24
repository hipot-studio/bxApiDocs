<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\SimpleReasoning;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Im\V2\Application\Features;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Result;
use Bitrix\Main\Loader;

/**
 * Lifecycle of the plan a placeholder carries. The arithmetic over the plan itself belongs to
 * ReasoningPlanPosition.
 */
class ReasoningPlanLifecycle
{
	/**
	 * PLAN-01: the name of the placeholder param carrying the plan. Held here rather than taken from
	 * Message\Params so that an im without the plan in its registry costs a no-op instead of an
	 * undefined constant: the terminal paths read this param on every turn, feature or no feature.
	 * ReasoningPlanLifecycleContractTest keeps the copy equal to the registry.
	 */
	public const PLAN_PARAM = 'COPILOT_SIMPLE_REASONING_PLAN';

	// Turn paths that stop the reasoning plan, as recorded in the lifecycle log.
	public const TERMINAL_PATH_SUCCESS = 'success';
	public const TERMINAL_PATH_ERROR = 'error';
	public const TERMINAL_PATH_SESSION_EXPIRED = 'sessionExpired';
	public const TERMINAL_PATH_AGENT_ROUTE = 'agentRoute';
	public const TERMINAL_PATH_STOP_REQUEST = 'stopRequest';

	public function __construct(
		private readonly TracedLogger $logger,
		private readonly ReasoningPlanPosition $planPosition,
	)
	{
	}

	/**
	 * Must be called before a terminal path touches the bubble: deleting the bubble takes the plan
	 * with it, and the reached position can no longer be read from anywhere.
	 */
	public function readPlan(?Message $placeholder): array
	{
		if ($placeholder === null)
		{
			return [];
		}

		return $this->planPosition->readFromMessage($placeholder);
	}

	/** A closed feature never wrote a plan onto the placeholder, so callers can stop before reading it. */
	public function isEnabled(): bool
	{
		return Loader::includeModule('im')
			&& $this->isSupportedByIm()
			&& $this->isFeatureOptionEnabled()
		;
	}

	/** @internal protected only as a test seam (a test must not change portal flags); not a stable override point. */
	protected function isFeatureOptionEnabled(): bool
	{
		return Features::isCopilotSimpleReasoningAvailable();
	}

	/**
	 * An im that does not know PLAN_PARAM falls back to a plain string param, so the plan would be
	 * written in a shape no client can read. Answering false keeps the feature off until im catches
	 * up, instead of letting the option alone turn on a half-delivered plan.
	 *
	 * @internal protected only as a test seam; not part of the service surface.
	 */
	protected function isSupportedByIm(): bool
	{
		return defined(Message\Params::class . '::COPILOT_SIMPLE_REASONING_PLAN');
	}

	/**
	 * Clears the plan from a placeholder that outlived the turn. Decided on the presence of the param,
	 * not the shape of its value: a malformed plan has to leave the bubble too. The cleared name is
	 * listed explicitly in the pull — the client merge is not guaranteed to reset a key that is merely
	 * absent from the full param set. Pass $position if the caller already read the clock for its own
	 * output, so the record and that output do not disagree.
	 */
	public function dropPlanParam(
		Message $message,
		?string $contextId,
		string $terminalPath = self::TERMINAL_PATH_AGENT_ROUTE,
		?int $position = null
	): void
	{
		$params = $message->getParams();
		if (!$params->isSet(self::PLAN_PARAM))
		{
			return;
		}

		$plan = $this->planPosition->readFromMessage($message);

		$params->get(self::PLAN_PARAM)->unsetValue();
		$saveResult = $params->save();
		if (!$saveResult->isSuccess())
		{
			// The plan is still in the database, so the pull must not tell the clients otherwise:
			// the REST history would bring it back and the show would resume on the agent bubble.
			$this->logDropFailed($contextId, $terminalPath, $saveResult);

			return;
		}

		$this->sendClearedPlanPull($message, [self::PLAN_PARAM]);

		$this->logDropped(
			$contextId,
			$terminalPath,
			$position ?? $this->planPosition->position($plan, time()),
			$this->planPosition->countSteps($plan),
		);
	}

	/**
	 * Closes a terminal path, taking $plan as read before the path touched the bubble. A surviving
	 * bubble must have the plan cleared, otherwise the clients keep playing it until the expiry
	 * cleanup removes it. Only the caller knows whether its path left the bubble in place.
	 */
	public function finishOnTerminalPath(
		?Message $placeholder,
		array $plan,
		?string $contextId,
		string $terminalPath,
		bool $placeholderSurvived
	): void
	{
		if ($placeholder === null || !$placeholderSurvived)
		{
			$this->logDroppedByPath($contextId, $terminalPath, $plan);

			return;
		}

		$this->dropPlanParam($placeholder, $contextId, $terminalPath);
	}

	/**
	 * Clears the plan off a bubble known only by its id — the shape a terminal path has on hand when
	 * its deletion did not go through. Reading the message here keeps that cost off the paths that
	 * delete the bubble as intended.
	 */
	public function dropPlanOfSurvivingPlaceholder(
		int $chatId,
		int $pendingMessageId,
		?string $contextId,
		string $terminalPath
	): void
	{
		$placeholder = Chat::getInstance($chatId)->getMessage($pendingMessageId);
		if ($placeholder === null)
		{
			return;
		}

		$this->dropPlanParam($placeholder, $contextId, $terminalPath);
	}

	/**
	 * The plan is gone with the deleted placeholder; recording the position it had reached keeps a
	 * divergence between show and fold traceable.
	 */
	public function logDroppedWithPlaceholder(
		int $chatId,
		?int $pendingMessageId,
		?string $contextId,
		string $terminalPath
	): void
	{
		if ($pendingMessageId === null)
		{
			return;
		}

		$message = Chat::getInstance($chatId)->getMessage($pendingMessageId);
		if ($message === null)
		{
			return;
		}

		$this->logDroppedByPath($contextId, $terminalPath, $this->readPlan($message));
	}

	public function logDropped(?string $contextId, string $terminalPath, int $position, int $stepCount): void
	{
		$this->logger->info(sprintf(
			'Simple reasoning plan dropped. Context ID: %s, Terminal path: %s, Position: %s of %s',
			$contextId ?? '',
			$terminalPath,
			$position,
			$stepCount,
		));
	}

	/** @internal protected only as a test seam (unit tests stub the real pull publish); not a stable override point. */
	protected function sendClearedPlanPull(Message $message, array $paramNames): void
	{
		(new Message\Param\PushService())->sendPull($message, $paramNames);
	}

	private function logDroppedByPath(?string $contextId, string $terminalPath, array $plan): void
	{
		if ($plan === [])
		{
			return;
		}

		$this->logDropped(
			$contextId,
			$terminalPath,
			$this->planPosition->position($plan, time()),
			$this->planPosition->countSteps($plan),
		);
	}

	private function logDropFailed(?string $contextId, string $terminalPath, Result $saveResult): void
	{
		$this->logger->error(sprintf(
			'Simple reasoning plan drop failed. Context ID: %s, Terminal path: %s, Errors: %s',
			$contextId ?? '',
			$terminalPath,
			implode('; ', $saveResult->getErrorMessages()),
		));
	}
}
