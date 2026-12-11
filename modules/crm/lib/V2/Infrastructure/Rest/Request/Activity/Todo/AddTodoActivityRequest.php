<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity\Todo;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Activity\TodoActivityMapper;
use Bitrix\Main\HttpRequest;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\FieldsStructure;

/**
 * `crm.<entity>.activity.todo.add`: the fields of the new to-do, checked by the attributes of
 * {@see \Bitrix\Crm\V2\Infrastructure\Rest\Dto\Activity\TodoActivityDto} for the group `add`.
 */
final class AddTodoActivityRequest extends Request
{
	public FieldsStructure $fields;

	public static function create(HttpRequest $httpRequest, string $dtoClass, array $options = []): Request
	{
		/** @var self $request */
		$request = parent::create($httpRequest, $dtoClass, $options);
		TodoActivityMapper::validate($request->fields, 'add', $request);

		return $request;
	}
}
