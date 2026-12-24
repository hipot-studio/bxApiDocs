<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Access;

use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionAccess;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Access\FieldAccessContext;
use Bitrix\Rest\V3\Access\FieldAccessProvider;

final class DataConnectionFieldAccessProvider implements FieldAccessProvider
{
	public function decide(FieldAccessContext $context): Result
	{
		return (new DataConnectionAccess())->checkUserReadiness($context->userId);
	}
}
