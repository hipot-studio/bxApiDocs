<?php

namespace Bitrix\Sign\Type\HandOut;

/**
 * State of a hand-out operation. The operation is queued at the press of the button, closes as done
 * when no unprocessed position is left, and turns failed when its waiting term has run out: the
 * agent has no state of its own between those, so the moment a position is being worked on is not
 * a state of the operation.
 */
enum HandOutStatus: string
{
	case Queued = 'queued';
	case Done = 'done';
	case Failed = 'failed';

	/**
	 * States of an operation whose positions may still be waiting, so the waiting term applies to it.
	 *
	 * @return list<self>
	 */
	public static function getUnfinished(): array
	{
		return [self::Queued];
	}
}
