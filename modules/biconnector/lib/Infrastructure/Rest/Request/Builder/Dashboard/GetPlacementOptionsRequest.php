<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Request\Builder\Dashboard;

use Bitrix\BIConnector\Infrastructure\Rest\Exception\Builder\BuilderRequestValidationException;
use Bitrix\Main\Error;
use Bitrix\Main\HttpRequest;
use Bitrix\Rest\V3\Interaction\Request\Request;

final class GetPlacementOptionsRequest extends Request
{
	public ?int $dashboardId = null;

	public ?int $contextGroupId = null;

	public static function create(HttpRequest $httpRequest, string $dtoClass, array $options = []): self
	{
		$request = parent::create($httpRequest, $dtoClass, $options);
		$input = $httpRequest->getJsonList()->getValues();
		if ((array_key_exists('dashboardId', $input) && $input['dashboardId'] === null)
			|| (array_key_exists('contextGroupId', $input) && $input['contextGroupId'] === null))
		{
			throw new BuilderRequestValidationException([new Error('Invalid placement arguments.')]);
		}

		return $request;
	}
}
