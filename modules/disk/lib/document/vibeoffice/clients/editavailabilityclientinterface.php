<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Clients;

use Bitrix\Main\Result;

interface EditAvailabilityClientInterface extends ProtocolClientInterface
{
	public function editAvailability(string $hostDocKey): Result;
}
