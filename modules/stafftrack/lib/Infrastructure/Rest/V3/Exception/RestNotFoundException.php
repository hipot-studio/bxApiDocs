<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception;

use Bitrix\Rest\V3\Exception\EntityNotFoundException;

final class RestNotFoundException extends EntityNotFoundException
{
	protected const STATUS = \CRestServer::STATUS_NOT_FOUND;

	protected function getClassWithPhrase(): string
	{
		return EntityNotFoundException::class;
	}
}
