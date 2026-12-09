<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity\BaseSettingsSummary;

/**
 * One item of the summary of the base settings row: a short caption and the readable value. Display-only, never
 * persisted: the write path cuts it out of the rules before they reach the template.
 */
final class SummaryItem implements \JsonSerializable
{
	public function __construct(
		public readonly string $label,
		public readonly string $value,
		public readonly SummaryItemState $state,
	) {}

	/** @return array{label: string, value: string, state: string} */
	public function jsonSerialize(): array
	{
		return [
			'label' => $this->label,
			'value' => $this->value,
			'state' => $this->state->value,
		];
	}
}
