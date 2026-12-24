<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\Request;

use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;

final class CheckInListRequest extends Request
{
	public ?int $userId = null;
	public string $dateFrom;
	public string $dateTo;
	public ?FilterStructure $filter = null;
	public ?PaginationStructure $pagination = null;
	public ?string $pageToken = null;
}
