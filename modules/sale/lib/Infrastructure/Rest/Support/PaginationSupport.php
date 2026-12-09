<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Support;

use Bitrix\Rest\V3\Structure\PaginationStructure;

/**
 * Limit and offset of a list request.
 *
 * The default limit applies even when the client sends no pagination at all: an unbounded
 * selection must never leave the layer.
 */
final class PaginationSupport
{
	public static function getLimit(?PaginationStructure $pagination): int
	{
		return $pagination?->getLimit() ?? PaginationStructure::DEFAULT_LIMIT;
	}

	public static function getOffset(?PaginationStructure $pagination): int
	{
		return $pagination?->getOffset() ?? 0;
	}

	public static function isLimitAcceptable(?PaginationStructure $pagination): bool
	{
		return self::isAcceptableLimit(self::getLimit($pagination));
	}

	/**
	 * The single rule for a selection limit, shared with the cursor ({@see TailSupport}).
	 *
	 * `Rest\V3\Structure\PaginationStructure::create()` itself refuses a limit whose integer part is
	 * below 1, so a page parsed from a request never arrives here with such a limit. The cursor still
	 * does: `Rest\V3\Structure\CursorStructure::create()` refuses only `== 0` *before* casting to int
	 * and then takes `min((int)$limit, MAX_LIMIT)`, so a fractional cursor limit such as 0.5 arrives
	 * here as 0, and a negative one arrives intact. A limit that is not positive leaves the ORM query
	 * without a LIMIT at all (`Main\ORM\Query\Query::buildQuery()` adds the top clause only when the
	 * limit is positive), handing out the whole table — and the offset with it. The rule therefore
	 * stays on this side, one for the cursor and for any structure assembled by code.
	 */
	public static function isAcceptableLimit(int $limit): bool
	{
		return $limit > 0;
	}
}
