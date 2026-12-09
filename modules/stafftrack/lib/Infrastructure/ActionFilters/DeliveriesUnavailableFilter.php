<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\ActionFilters;

use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Public\Provider\Delivery\DeliveriesAvailabilityProvider;

/**
 * Answers every action of the deliveries section with one code while the section is unavailable to the caller.
 */
final class DeliveriesUnavailableFilter extends Base
{
	public function __construct(
		private readonly DeliveriesAvailabilityProvider $availability = new DeliveriesAvailabilityProvider(),
	)
	{
		parent::__construct();
	}

	public function onBeforeAction(Event $event): ?EventResult
	{
		if ($this->availability->isAvailable((int)CurrentUser::get()->getId()))
		{
			return null;
		}

		$this->addError(new Error('Deliveries are not available', DeliveryErrorCode::UNAVAILABLE));

		return new EventResult(EventResult::ERROR, null, null, $this);
	}
}
