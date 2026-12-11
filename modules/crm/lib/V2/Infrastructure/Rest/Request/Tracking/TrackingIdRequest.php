<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Tracking;

use Bitrix\Main\Error;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * The one point of tracking to act on, named by its identifier: the request of `crm.tracking.site.delete` and the
 * base of the other requests by ID - {@see TrackingGetRequest} (`crm.tracking.site.get`) adds the fields to answer,
 * {@see TrackingUpdateRequest} (`crm.tracking.site.update`, `crm.tracking.b24site.update`) the values to write.
 *
 * The standard update and delete of REST V3 may address a set by `filter`; changing a set of points is not a hidden
 * ability of these methods, so a `filter` the client did send is refused rather than ignored.
 */
class TrackingIdRequest extends Request
{
	#[NotEmpty]
	#[PositiveNumber]
	public int $id;

	/**
	 * @throws RequestValidationException when the body carries `filter`, whatever stands in it
	 */
	public static function create(HttpRequest $httpRequest, string $dtoClass, array $options = []): Request
	{
		if (array_key_exists('filter', $httpRequest->getJsonList()->getValues()))
		{
			throw new RequestValidationException([
				new Error(new LocalizableMessage('CRM_V2_REST_TRACKING_FILTER_REFUSED'), 'filter'),
			]);
		}

		return parent::create($httpRequest, $dtoClass, $options);
	}
}
