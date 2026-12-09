<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\OfficesOnboarding;

enum PortalStage: string
{
	case NONE = 'none';
	case STAGE1 = 'stage1';
	case STAGE2 = 'stage2';
}
