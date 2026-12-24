<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Request\Builder\Dashboard;

use Bitrix\BIConnector\Infrastructure\Rest\Exception\Builder\BuilderRequestValidationException;
use Bitrix\Main\Error;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Validation\Rule\Length;
use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * Arguments of biconnector.builder.dashboard.add, named as create_dashboard names them.
 */
final class CreateDashboardRequest extends Request
{
	/** Title of the dashboard; blank is refused, and so is one longer than the column holds. */
	#[Length(min: 1, max: 128)]
	public string $name;

	/** Description, as in the "About the report" form; omitted leaves none. */
	public ?string $description = null;

	public ?array $groupIds = null;

	public static function create(HttpRequest $httpRequest, string $dtoClass, array $options = []): self
	{
		$request = parent::create($httpRequest, $dtoClass, $options);
		$input = $httpRequest->getJsonList()->getValues();
		if (array_key_exists('groupIds', $input) && $input['groupIds'] === null)
		{
			throw new BuilderRequestValidationException([new Error('Invalid dashboard groups.')]);
		}

		return $request;
	}
}
