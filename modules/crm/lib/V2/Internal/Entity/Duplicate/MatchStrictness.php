<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Duplicate;

enum MatchStrictness: string
{
	case EXACT = 'exact';
	case NORMALIZED = 'normalized';
	case PARTIAL = 'partial';
	case TYPO = 'typo';

	/**
	 * Which form of a value this level compares by: `exact` is the only level that looks at a
	 * value as it lies on the record, byte for byte; the other three compare its normalized form.
	 * This is a property of the level itself, not of whoever applies it — the single place every
	 * consumer of a {@see ValuePair} (key building, pair matching) defers to instead of repeating
	 * the rule on its own.
	 */
	public function valueToCompare(ValuePair $pair): string
	{
		return match ($this)
		{
			self::EXACT => $pair->original,
			self::NORMALIZED, self::PARTIAL, self::TYPO => $pair->normalized,
		};
	}
}

