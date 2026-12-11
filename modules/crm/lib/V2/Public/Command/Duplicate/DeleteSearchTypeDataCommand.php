<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Duplicate;

use Bitrix\Crm\V2\Internal\Service\Duplicate\Handler\DeleteSearchTypeDataCommandHandler;
use Bitrix\Main\Command\CommandInterface;
use Bitrix\Main\Result;

final class DeleteSearchTypeDataCommand implements CommandInterface
{
	public function __construct(private readonly int $entityTypeId)
	{
	}

	public function getEntityTypeId(): int
	{
		return $this->entityTypeId;
	}

	public function run(): Result
	{
		return (new DeleteSearchTypeDataCommandHandler())->handle($this);
	}
}
