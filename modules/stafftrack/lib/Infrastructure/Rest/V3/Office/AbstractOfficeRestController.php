<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office;

use Bitrix\StaffTrack\Infrastructure\Rest\V3\AbstractRestController;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\RestFeatureAvailability;

abstract class AbstractOfficeRestController extends AbstractRestController
{
	protected function getFeatureAvailability(): RestFeatureAvailability
	{
		return new OfficesRestFeature();
	}
}
