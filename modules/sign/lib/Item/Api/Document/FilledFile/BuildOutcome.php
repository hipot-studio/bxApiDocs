<?php

namespace Bitrix\Sign\Item\Api\Document\FilledFile;

/**
 * How the caller has to treat the answer of a filled file build.
 *
 * The service tells a repeatable failure from a terminal one by an error code of its own; the
 * outcome carries that decision so a caller never reads the codes.
 */
enum BuildOutcome
{
	/**
	 * The file is built and its content came with the answer.
	 */
	case SUCCESS;

	/**
	 * The build did not happen, and the same pair can still succeed later.
	 */
	case RETRYABLE_FAILURE;

	/**
	 * The pair cannot be built at all: a repeat meets the same answer.
	 */
	case TERMINAL_FAILURE;

	/**
	 * The service knows no such route, so its version is older than the portal one.
	 */
	case ROUTE_MISSING;
}
