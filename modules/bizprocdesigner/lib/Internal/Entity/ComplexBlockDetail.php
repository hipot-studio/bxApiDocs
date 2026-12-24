<?php

namespace Bitrix\BizprocDesigner\Internal\Entity;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * Complex-node detail for the AI block catalog (DTO-02): the dictionary of allowed sub-actions,
 * the fixed document type and whether the node takes a filter, a condition and a loop in the current environment.
 *
 * Emitted additively by {@see BlockTypeDetail::toArray()} under the `complexActions` key; the whole
 * block is `null` for non-complex blocks (simple/trigger/operators), so the catalog JSON is unchanged
 * for them. The detail is derived from the same source as the manual editor
 * ({@see \Bitrix\Bizproc\Internal\Service\Activity\ComplexActivityService}), not a parallel AI description.
 */
class ComplexBlockDetail implements Arrayable
{
	/**
	 * @param list<ComplexNodeAction> $nodeActions allowed sub-actions (empty list for `switchnode`)
	 * @param array|null $fixedDocumentType fixed document type; `null` when the node has no FixedDocumentComplexActivity
	 * @param bool $filterSupported node-filter availability, mirroring `availableBlocks.filter.available`
	 *        of the node: its block descriptor decides, and only a node without one falls back to the
	 *        runtime gate (a filter-result resolver for the effective document module)
	 * @param bool $conditionSupported whether the node accepts condition rules, mirroring
	 *        `availableBlocks.condition.available` - the same flag
	 *        {@see \Bitrix\BizprocDesigner\Internal\Command\Activity\Complex\ValidateSingleRuleCommand}
	 *        judges a condition construction by on save. `true` for a node with no descriptor, which is what
	 *        {@see \Bitrix\Bizproc\Activity\Dto\Complex\BlockAvailability::legacyDefault()} offers it.
	 *        Published beside the filter flag (ADR-agent-complex-node-conditions-2026-09-22 revisits the
	 *        earlier decision to withhold it): the agent has to know where a condition belongs before it
	 *        writes one, and the described `condition` type says that only by its presence.
	 * @param bool $loopSupported whether the node accepts a loop in its rules, mirroring
	 *        `availableBlocks.loop.available`, which the save path judges a loop construction by
	 */
	public function __construct(
		public readonly array $nodeActions,
		public readonly ?array $fixedDocumentType,
		public readonly bool $filterSupported,
		public readonly bool $conditionSupported = true,
		public readonly bool $loopSupported = true,
		public readonly bool $baseSettingsSupported = false,
	) {}

	public function toArray(): array
	{
		return [
			'nodeActions' => array_map(
				static fn(ComplexNodeAction $action): array => $action->toArray(),
				$this->nodeActions,
			),
			'fixedDocumentType' => $this->fixedDocumentType,
			'filterSupported' => $this->filterSupported,
			'conditionSupported' => $this->conditionSupported,
			'loopSupported' => $this->loopSupported,
			'baseSettingsSupported' => $this->baseSettingsSupported,
		];
	}
}
