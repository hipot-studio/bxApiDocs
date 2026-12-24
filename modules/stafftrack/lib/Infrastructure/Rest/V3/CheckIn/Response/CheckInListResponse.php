<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\Response;

use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;

/**
 * Response of stafftrack.checkin.list: the marks plus the token of the next page, null on the last page.
 */
final class CheckInListResponse extends ListResponse
{
	public function __construct(
		DtoCollection $items,
		public ?string $nextPageToken,
	)
	{
		parent::__construct($items);
	}
}
