<?php

declare(strict_types=1);

namespace Bitrix\Booking\Entity\Booking;

use Bitrix\Booking\Internals\Service\DictionaryTrait;

enum BookingDealFailReason: string
{
	use DictionaryTrait;

	case NoDealPermission = 'no_deal_permission';
	case NoCategoryPermission = 'no_category_permission';
	case CategoryNotFound = 'category_not_found';
	case AddFailed = 'add_failed';
}
