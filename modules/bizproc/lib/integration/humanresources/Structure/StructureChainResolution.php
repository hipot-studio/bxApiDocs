<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\HumanResources\Structure;

/**
 * The climb of a user as an ordered chain: step k holds the authorized members of the k-th authorized
 * nodes of every chain of the user in the branch, and the branches of the author follow one another whole.
 * An employee is kept on the earliest step that asked for him whatever branch that was, a step that keeps
 * nobody is dropped and the rest move up, so the count of the steps is the count of the approvals the
 * chain asks for.
 */
final class StructureChainResolution
{
	/**
	 * @param list<list<int>> $steps users of every step, in the order of the climb
	 * @param string|null $reason one of the StructureResolution::REASON_* codes when the chain is empty
	 * @param array<string, array<int, list<string>>> $appliedNodes branch value => nodeId => authority
	 *   codes applied at the node, the branches in the order they were walked
	 * @param bool $truncated a step the climb reached was dropped by the depth limit
	 */
	public function __construct(
		public readonly array $steps,
		public readonly ?string $reason,
		public readonly array $appliedNodes,
		public readonly bool $truncated = false,
	)
	{
	}

	public function isEmpty(): bool
	{
		return $this->steps === [];
	}
}
