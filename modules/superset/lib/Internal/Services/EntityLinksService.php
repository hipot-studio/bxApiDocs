<?php

namespace Bitrix\Superset\Internal\Services;

use Bitrix\Main;
use Bitrix\Superset\Internal\Api;
use Bitrix\Superset\Internal\HttpStatus;
use Bitrix\Superset\Internal\Support\AbstractSupersetContext;

final class EntityLinksService extends AbstractSupersetContext
{
	public function setEntityLinks(array $map): Main\Result
	{
		$requestResult = (new Api\EntityLinks($this->connector))->setEntityLinks($map);
		if (!in_array($requestResult->getHttpStatus(), [HttpStatus::OK, HttpStatus::NO_CONTENT], true))
		{
			return $this->createRequestErrorResult($requestResult, 'Setting entity links for Superset instance');
		}

		return new Main\Result();
	}
}
