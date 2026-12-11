<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity\Todo;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Activity\TodoActivityMapper;
use Bitrix\Main\Error;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\FieldsStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;

/**
 * `crm.<entity>.activity.todo.update`: which to-do to change, the fields to write into it, checked for the group
 * `update`, and the fields of the answer. Empty `fields` change nothing and answer the to-do.
 *
 * A to-do is changed one at a time: the update of a set by `filter` of the standard request is refused rather
 * than left unread.
 */
final class UpdateTodoActivityRequest extends Request
{
	private const FILTER = 'filter';

	#[NotEmpty]
	#[PositiveNumber]
	public int $id;

	public FieldsStructure $fields;

	public ?SelectStructure $select = null;

	/**
	 * @throws RequestValidationException when the body carries `filter`, whatever else it carries
	 */
	public static function create(HttpRequest $httpRequest, string $dtoClass, array $options = []): Request
	{
		try
		{
			/** @var self $request */
			$request = parent::create($httpRequest, $dtoClass, $options);
		}
		catch (\Throwable $refusal)
		{
			self::refuseFilter($httpRequest);

			throw $refusal;
		}

		self::refuseFilter($httpRequest);
		TodoActivityMapper::validate($request->fields, 'update', $request);

		return $request;
	}

	/**
	 * @throws RequestValidationException
	 */
	private static function refuseFilter(HttpRequest $httpRequest): void
	{
		if (array_key_exists(self::FILTER, $httpRequest->getJsonList()->getValues()))
		{
			throw new RequestValidationException([
				new Error('A to-do is changed by its id; filter is not accepted.', self::FILTER),
			]);
		}
	}
}
