<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Duplicate;

/**
 * One value of a rule field as it was read off an item, paired with its normalized form. Which
 * form a strictness level compares by is {@see MatchStrictness::valueToCompare()}'s decision.
 */
final readonly class ValuePair
{
	/**
	 * @param string $keyScope which shape of the value this is, when a field offers a value in
	 *     several shapes at once. Blocking keys are scoped by it so that shapes land in separate
	 *     buckets: a card's own two shapes can reduce to the same key (a full name and its
	 *     initials share a five-character prefix), and the key table holds one value per key per
	 *     card — unscoped, the second shape would overwrite the first and be lost. Empty for a
	 *     field with a single shape, which is every field but the person's name. Not stored: by
	 *     comparison time the shapes are already in the same list and it no longer matters which
	 *     is which.
	 */
	public function __construct(
		public string $original,
		public string $normalized,
		public string $keyScope = '',
	)
	{
	}
}

