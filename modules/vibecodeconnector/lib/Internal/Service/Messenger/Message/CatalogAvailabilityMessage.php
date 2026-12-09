<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Messenger\Message;

use Bitrix\Main\Messenger\Entity\AbstractMessage;

final class CatalogAvailabilityMessage extends AbstractMessage
{
	public const QUEUE = 'vibecodeconnector.catalog_availability';

	public function __construct(
		public int $catalogItemId = 0,
		public int $userId = 0,
		public int $afterId = 0,
		public int $maxId = 0,
	) {}
}
