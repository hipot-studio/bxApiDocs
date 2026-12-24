<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Request\DataConnection;

use Bitrix\Rest\V3\Interaction\Request\Request;

final class GetCapabilitiesRequest extends Request
{
	public ?string $kind = null;

	public string $language;
}
