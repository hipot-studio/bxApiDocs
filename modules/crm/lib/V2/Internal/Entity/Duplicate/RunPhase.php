<?php

namespace Bitrix\Crm\V2\Internal\Entity\Duplicate;

enum RunPhase: string
{
	case Preparing = 'preparing';
	case Counting = 'counting';
	case Keys = 'keys';
	case Groups = 'groups';
	case AutoMerge = 'auto_merge';
}
