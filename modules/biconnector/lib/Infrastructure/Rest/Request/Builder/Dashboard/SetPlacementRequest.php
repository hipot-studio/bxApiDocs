<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Request\Builder\Dashboard;

use Bitrix\BIConnector\Infrastructure\Rest\Exception\Builder\BuilderRequestValidationException;
use Bitrix\Main\Error;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Rest\V3\Interaction\Request\Request;

final class SetPlacementRequest extends Request
{
	#[PositiveNumber]
	public int $dashboardId;

	public ?array $groupIds = null;
	public ?array $membership = null;
	public ?array $scopeSelection = null;

	private array $present = [];

	public static function create(HttpRequest $httpRequest, string $dtoClass, array $options = []): self
	{
		$request = parent::create($httpRequest, $dtoClass, $options);
		$input = $httpRequest->getJsonList()->getValues();
		foreach (['groupIds', 'membership', 'scopeSelection'] as $field)
		{
			if (array_key_exists($field, $input))
			{
				if ($input[$field] === null)
				{
					throw new BuilderRequestValidationException([new Error('Invalid placement arguments.')]);
				}
				$request->present[] = $field;
			}
		}

		return $request;
	}

	public function toCommandInput(): array
	{
		$input = ['dashboardId' => $this->dashboardId];
		foreach ($this->present as $field)
		{
			$input[$field] = $this->$field;
		}

		return $input;
	}
}
