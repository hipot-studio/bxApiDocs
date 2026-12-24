<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Request;

use Bitrix\Rest\V3\Interaction\Request\ListRequest;

final class OfficeListRequest extends ListRequest
{
	public ?string $search = null;
}
