<?php

namespace Bitrix\Sign\Item\Protocol;

use Bitrix\Sign\Contract;

final class ProtocolReadOptions implements Contract\Item
{
	public const DEFAULT_LIMIT = 20;
	public const MAX_LIMIT = 200;

	public function __construct(
		/**
		 * Where the reader stands in the order of the protocol. The next page is read as everything after that
		 * position: a member who signs while the reader walks moves inside the order, and a page counted from
		 * the beginning would then skip somebody or hand them over twice.
		 */
		public readonly ?ProtocolCursor $cursor = null,
		public readonly int $limit = self::DEFAULT_LIMIT,
		/**
		 * An avatar costs a file lookup and an image resize per row, and the printable protocol shows no
		 * avatars at all: on thousands of members that price would be paid for nothing.
		 */
		public readonly bool $includeAvatars = true,
		/**
		 * Absolute moment ({@see microtime()}) after which the requisites are no longer requested. The
		 * printable page walks the whole document in one request and passes one deadline for all its pages:
		 * a per page budget would be checked after the call it is meant to prevent.
		 */
		public readonly ?float $signatureDataDeadline = null,
		/**
		 * The header is the same for every page of the document, and the printable page needs its totals
		 * before it decides whether to walk the members at all. Such a request reads no members instead of
		 * reading a row and throwing it away with the users and the departments it cost.
		 */
		public readonly bool $includeRows = true,
		/**
		 * Number of visible members to skip. The screen of the protocol offers numbered pages, and a page
		 * number is an offset; the json endpoint keeps addressing pages by cursor, which survives members
		 * added while the reader is walking. Named together with a cursor, the offset wins: it is the more
		 * specific way to name a page.
		 */
		public readonly ?int $offset = null,
	)
	{
	}

	public function isPageAddressedByOffset(): bool
	{
		return $this->offset !== null;
	}

	public function getNormalizedOffset(): int
	{
		return max((int)$this->offset, 0);
	}

	public function getNormalizedLimit(): int
	{
		if ($this->limit < 1)
		{
			return self::DEFAULT_LIMIT;
		}

		return min($this->limit, self::MAX_LIMIT);
	}
}
