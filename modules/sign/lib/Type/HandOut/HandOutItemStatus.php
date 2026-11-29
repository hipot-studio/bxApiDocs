<?php

namespace Bitrix\Sign\Type\HandOut;

/**
 * State of a single position of a hand-out operation. The names are the normative ones of ALG-01:
 * Waiting is WAITING, Issued is ISSUED, Skipped is SKIPPED, Failed is FAILED. Waiting is the only
 * state the queue takes: a position leaves the queue by reaching one of the three others.
 */
enum HandOutItemStatus: string
{
	case Waiting = 'waiting';
	case Issued = 'issued';
	case Skipped = 'skipped';
	case Failed = 'failed';
}
