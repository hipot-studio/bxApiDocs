<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task\Action\Add;

use Bitrix\Tasks\Integration\Disk;
use Bitrix\Tasks\V2\Internal\LoggerInterface;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\Config\AddConfig;
use Throwable;

class CleanupUnattachedFiles
{
	public function __construct(
		private readonly AddConfig $config,
		private readonly LoggerInterface $logger,
	)
	{
	}

	public function __invoke(): void
	{
		try
		{
			Disk::deleteUnattachedFiles(
				$this->config->getRuntime()->getClonedAttachmentIds(),
				$this->config->getUserId(),
			);
		}
		catch (Throwable $exception)
		{
			$this->logger->logError($exception);
		}
	}
}
