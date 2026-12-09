<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * Whether the executor form has response fields (DTO-01).
 */
enum FieldsMode: string
{
	case None = 'none';
	case Custom = 'custom';
}
