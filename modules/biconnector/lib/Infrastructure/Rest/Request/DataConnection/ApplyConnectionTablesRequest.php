<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Request\DataConnection;

use Bitrix\Rest\V3\Interaction\Request\Request;

final class ApplyConnectionTablesRequest extends Request
{
	public array $resourceRef;

	public array $manifest;

	public string $manifestHash;

	public array $tableGroupIds;
}
