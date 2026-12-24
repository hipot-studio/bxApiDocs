<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\Request;

use Bitrix\Rest\V3\Interaction\Request\Request;

final class CheckInDistanceListRequest extends Request
{
	public string $dateFrom;
	public string $dateTo;
	public ?CheckInDistancePaginationStructure $pagination = null;
}
