<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Response;

use Bitrix\Rest\V3\Interaction\Response\Response;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\DiskFileDto;

final class GetDiskFileResponse extends Response
{
	public function __construct(public DiskFileDto $item)
	{
	}
}
