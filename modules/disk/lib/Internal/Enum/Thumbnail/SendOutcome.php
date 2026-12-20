<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Enum\Thumbnail;

/**
 * What became of an attempt to build a thumbnail, as the queue sees it.
 */
enum SendOutcome
{
	/** The command is accepted and its callback is awaited. */
	case Sent;
	/** A temporary refusal: the row is tried again later. */
	case Retry;
	/** A final refusal: the file keeps its icon. */
	case Fail;
	/** The kind cannot be built on this portal now: the row waits without spending an attempt. */
	case Disabled;
	/** The upload is obsolete: stop eager work, retaining recent sends for accounting and a later lazy display. */
	case Dropped;
}
