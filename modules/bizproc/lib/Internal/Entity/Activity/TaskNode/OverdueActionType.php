<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * Discriminator of the overdue action (DTO-01).
 */
enum OverdueActionType: string
{
	case AutoReject = 'autoReject';
	case Reassign = 'reassign';
}
