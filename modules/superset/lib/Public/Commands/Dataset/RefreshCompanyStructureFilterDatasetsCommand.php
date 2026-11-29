<?php

namespace Bitrix\Superset\Public\Commands\Dataset;

use Bitrix\Main\Result;
use Bitrix\Superset\Internal\Connector\SupersetInstance;
use Bitrix\Superset\Internal\Services\CompanyStructureFilterDatasetRefresher;
use Bitrix\Superset\Public\Commands\Support\AbstractServerCommand;
use Bitrix\Superset\Public\Dto\ServerConnectionDto;
use Bitrix\Superset\Public\Dto\ServerReferenceDto;
use Bitrix\Superset\Public\Support\TokenWriterInterface;

final class RefreshCompanyStructureFilterDatasetsCommand extends AbstractServerCommand
{
	public function __construct(
		public readonly ServerReferenceDto|ServerConnectionDto $server,
		public readonly ?TokenWriterInterface $tokenWriter = null,
		public readonly ?float $totalTimeLimit = null,
	)
	{
	}

	protected function execute(): Result
	{
		$resolvedServer = $this->resolveServer($this->server);
		$connector = $this->createConnector($resolvedServer, $this->tokenWriter)
			?? new SupersetInstance($resolvedServer);
		if ($this->totalTimeLimit !== null)
		{
			$connector->limitTotalTime($this->totalTimeLimit);
		}

		return (new CompanyStructureFilterDatasetRefresher($resolvedServer, $connector))->run();
	}
}
