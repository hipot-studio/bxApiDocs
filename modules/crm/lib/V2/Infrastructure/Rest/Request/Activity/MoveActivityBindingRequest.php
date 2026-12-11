<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity;

use Bitrix\Crm\V2\Infrastructure\Rest\Request\Structure\ActivityBindingParentStructure;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * `crm.activity.binding.move`: the activity, the parent to unbind it from and the parent to bind it to instead.
 */
final class MoveActivityBindingRequest extends Request
{
	private const PARENT_PROPERTIES = ['from', 'to'];

	#[NotEmpty]
	#[PositiveNumber]
	public int $activityId;

	public ActivityBindingParentStructure $from;

	public ActivityBindingParentStructure $to;

	public static function create(HttpRequest $httpRequest, string $dtoClass, array $options = []): self
	{
		// read here to address a refusal to `from` or `to`: the structure itself is not told its property
		foreach (self::PARENT_PROPERTIES as $property)
		{
			$value = $httpRequest->getJsonList()->getRaw($property);
			if ($value !== null)
			{
				ActivityBindingParentStructure::of($value, $property);
			}
		}

		/** @var self $request */
		$request = parent::create($httpRequest, $dtoClass, $options);

		return $request;
	}
}
