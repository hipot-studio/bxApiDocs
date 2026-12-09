<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity\BaseSettingsSummary;

/**
 * How much of an item of the summary could be shown. Cases are declared from the best to the worst, and an item
 * takes the worst state of its values: unresolved > runtime > value.
 */
enum SummaryItemState: string
{
	case Value = 'value';
	case Runtime = 'runtime';
	case Unresolved = 'unresolved';

	public function worst(self $other): self
	{
		return $this->weight() >= $other->weight() ? $this : $other;
	}

	private function weight(): int
	{
		return match ($this)
		{
			self::Value => 0,
			self::Runtime => 1,
			self::Unresolved => 2,
		};
	}
}
