<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\ProcessControl;

/**
 * What happened to one handler of a dispatched event.
 */
enum ProcessControlDispatchStatus: string
{
	case Started = 'started';
	/** The starter created no run: the conditions of the node or an error of the start, the texts in errors. */
	case NotStarted = 'not_started';
	case Excluded = 'excluded';
	case Refused = 'refused';
	/** The start is put off till the moment the node asked for, and checked once more then. */
	case Deferred = 'deferred';
	/** The starter threw. */
	case Failed = 'failed';
}
