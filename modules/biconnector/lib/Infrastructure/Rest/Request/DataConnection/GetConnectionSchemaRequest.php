<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Request\DataConnection;

use Bitrix\Rest\V3\Interaction\Request\Request;

final class GetConnectionSchemaRequest extends Request
{
	public array $resourceRef;

	public ?string $cursor = null;

	public ?string $tableId = null;
}
