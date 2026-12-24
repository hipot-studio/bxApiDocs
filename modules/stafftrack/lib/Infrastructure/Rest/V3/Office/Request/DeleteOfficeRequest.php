<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Request;

use Bitrix\Rest\V3\Interaction\Request\Request;

final class DeleteOfficeRequest extends Request
{
	public int $id;
	public ?int $targetOfficeId = null;
}
