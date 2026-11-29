<?php

namespace Bitrix\BIConnector\Superset\Updater\Versions;

use Bitrix\BIConnector\Integration\Superset\SelfHostedConnectionService;
use Bitrix\BIConnector\Superset\Selfhost\SupersetHostMode;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Superset\Public\Commands\Dataset\RefreshCompanyStructureFilterDatasetsCommand;
use Bitrix\Superset\Public\Dto\ServerReferenceDto;

final class Version18 extends BaseVersion
{
	public const TOTAL_TIME_LIMIT = 10.0;

	private \Closure $findServerReference;
	private \Closure $runCommand;

	public function __construct(?\Closure $findServerReference = null, ?\Closure $runCommand = null)
	{
		$this->findServerReference = $findServerReference
			?? static fn(): ?ServerReferenceDto => (new SelfHostedConnectionService())->findServerReference();
		$this->runCommand = $runCommand
			?? static fn(AbstractCommand $command): Result => $command->run();
	}

	public function run(): Result
	{
		$result = new Result();
		if (!SupersetHostMode::isSelfHosted())
		{
			return $result;
		}

		try
		{
			$serverReference = ($this->findServerReference)();
			if ($serverReference === null)
			{
				return $result;
			}

			$refreshResult = ($this->runCommand)(new RefreshCompanyStructureFilterDatasetsCommand(
				$serverReference,
				totalTimeLimit: self::TOTAL_TIME_LIMIT,
			));
			$result->addErrors($refreshResult->getErrors());
		}
		catch (\Throwable $throwable)
		{
			$result->addError(new Error($throwable->getMessage()));
		}

		return $result;
	}
}
