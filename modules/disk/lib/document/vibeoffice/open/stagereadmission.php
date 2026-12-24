<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

/** Verified persistent evidence for leaving the exact reservation named by a signed stage. */
enum StageReadmission
{
	case Recovery;
	case Replacement;
}
