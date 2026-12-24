<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\AiAgent\Scenario\ProjectPulse;

enum SpreadStartBackfillOutcome: string
{
	case Updated = 'updated';
	case AlreadySet = 'already_set';
	case NoTrigger = 'no_trigger';
	case HasDraftOrPilot = 'has_draft_or_pilot';
	case RunDue = 'run_due';
	case Failed = 'failed';
}
