<?php

declare(strict_types=1);

namespace Bitrix\Mail\Infrastructure\Rest\Response;

use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;

/**
 * {result: true} as before, plus how much of the message has left CRM: only the activities the user
 * may delete are deleted, so the message may stay in CRM with the activities of others.
 */
class RemoveCrmActivityResponse extends DeleteResponse
{
	public function __construct(
		public int $deletedCount = 0,
		public int $totalCount = 0,
		public bool $complete = true,
	)
	{
		parent::__construct(true);
	}
}
