<?php

namespace Bitrix\Superset\Public\Commands\Cache;

use Bitrix\Main\Result;
use Bitrix\Superset\Internal\Services\CacheService;
use Bitrix\Superset\Public\Commands\Support\AbstractServerCommand;
use Bitrix\Superset\Public\Dto\ServerReferenceDto;

final class InvalidateSupersetTablesCacheCommand extends AbstractServerCommand
{
	public function __construct(
		public readonly ServerReferenceDto $server,
		public readonly array $tables,
		public readonly ?int $socketTimeout = null,
		public readonly ?int $streamTimeout = null,
	)
	{
	}

	protected function execute(): Result
	{
		return (new CacheService($this->resolveServer($this->server)))
			->invalidateTables($this->tables, $this->socketTimeout, $this->streamTimeout)
		;
	}
}
