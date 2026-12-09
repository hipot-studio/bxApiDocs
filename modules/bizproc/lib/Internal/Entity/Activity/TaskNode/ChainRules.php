<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * The buttons the sequential mode of the task node is driven by (C2): the answer that leads the chain one
 * step up, and the outcome an empty chain closes the node by. Both are ids of buttons of the very same
 * node - the check belongs to the validation of the configuration, which is the only place that knows
 * them ({@see \CBPTaskNode::validateAndParseConfig()}).
 */
final readonly class ChainRules implements Arrayable
{
	public function __construct(
		public string $continueButtonId,
		public string $emptyChainButtonId,
	) {}

	public static function tryFromArray(mixed $raw): ?self
	{
		if (!is_array($raw))
		{
			return null;
		}

		$continueButtonId = $raw['ContinueButtonId'] ?? null;
		$emptyChainButtonId = $raw['EmptyChainButtonId'] ?? null;

		// a half-filled rule is no rule: neither outcome of the chain would have a port to leave by
		if (
			!is_string($continueButtonId) || $continueButtonId === ''
			|| !is_string($emptyChainButtonId) || $emptyChainButtonId === ''
		)
		{
			return null;
		}

		return new self($continueButtonId, $emptyChainButtonId);
	}

	public function toArray(): array
	{
		return [
			'ContinueButtonId' => $this->continueButtonId,
			'EmptyChainButtonId' => $this->emptyChainButtonId,
		];
	}
}
