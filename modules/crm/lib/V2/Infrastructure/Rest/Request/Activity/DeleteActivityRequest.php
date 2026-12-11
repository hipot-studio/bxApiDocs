<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity;

use Bitrix\Main\Error;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * `crm.activity.delete`: one activity, by its identifier.
 *
 * A filter is refused rather than ignored: deleting a set of activities is not a hidden ability of this method.
 */
final class DeleteActivityRequest extends Request
{
	private const FILTER_PROPERTY = 'filter';

	#[NotEmpty]
	#[PositiveNumber]
	public int $id;

	public static function create(HttpRequest $httpRequest, string $dtoClass, array $options = []): self
	{
		/** @var self $request */
		$request = parent::create($httpRequest, $dtoClass, $options);
		// the base request coerces "7" and 7.0 into the integer silently
		if (!is_int($httpRequest->getJsonList()->getRaw('id')))
		{
			throw new InvalidRequestFieldTypeException('id', 'integer');
		}

		if (array_key_exists(self::FILTER_PROPERTY, $httpRequest->getJsonList()->getValues()))
		{
			throw new RequestValidationException([
				new Error(
					'Filter is not supported here: the method addresses a single activity by id.',
					self::FILTER_PROPERTY,
				),
			]);
		}

		return $request;
	}
}
