<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\MatchStrictness;

final class BlockingKeyBuilder
{
	public const FINGERPRINT_LENGTH = 32;
	public const PREFIX_LENGTH = 5;

	/**
	 * Every key the value must be indexed under. A pair the PairMatcher would accept is
	 * guaranteed to share at least one of these keys — otherwise the pair would never be
	 * compared at all.
	 *
	 * $value is a plain string on purpose: which form of the value the caller resolved before it
	 * gets here ({@see MatchStrictness::valueToCompare()}) is not this builder's concern.
	 *
	 * @return string[]
	 */
	public static function build(string $value, MatchStrictness $strictness): array
	{
		if ($value === '')
		{
			return [];
		}

		return match ($strictness)
		{
			// The key is the whole value at both levels; the two differ only in which form of the
			// value the caller passed in.
			MatchStrictness::EXACT, MatchStrictness::NORMALIZED => [$value],
			MatchStrictness::PARTIAL => [mb_substr($value, 0, self::PREFIX_LENGTH)],
			MatchStrictness::TYPO => throw new \InvalidArgumentException('Unsupported match strictness'),
		};
	}

	// The fingerprint is what actually reaches the database: equality of fixed-length hashes
	// does not depend on the collation of the underlying DBMS, while equality of raw keys does.
	// Always hashed, including the empty key, so KEY_HASH stays fixed-width regardless of caller.
	public static function fingerprint(string $key): string
	{
		return md5($key);
	}

}
