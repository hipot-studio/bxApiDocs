<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\HumanResources\Structure;

final class StructureResolution
{
	public const REASON_NO_NODES = 'ERR-002';
	public const REASON_NO_AUTHORIZED = 'ERR-003';

	/**
	 * @param int[] $userIds unique, in discovery order
	 * @param string|null $reason one of the REASON_* codes when the result is empty
	 * @param array<int, list<string>> $appliedNodes nodeId => authority codes applied at the node
	 */
	public function __construct(
		public readonly array $userIds,
		public readonly ?string $reason,
		public readonly array $appliedNodes,
	)
	{
	}

	public function isEmpty(): bool
	{
		return $this->userIds === [];
	}
}
