<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\Approval;

/**
 * The state of the review of an approval task by the automation for one performer: queued while the task waits
 * for the automation, or the outcome of a review that gave no decision.
 */
enum RunStatus: string
{
	case Queued = 'QUEUED';
	case NoMatch = 'NO_MATCH';
	case Manual = 'MANUAL';
	case Left = 'LEFT';
}
