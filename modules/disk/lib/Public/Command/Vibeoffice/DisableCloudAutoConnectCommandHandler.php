<?php

declare(strict_types=1);

namespace Bitrix\Disk\Public\Command\Vibeoffice;

use Bitrix\Disk\Document\Vibeoffice\Box\ConnectionGuard;
use Bitrix\Disk\Document\Vibeoffice\Cloud\CloudAutoConnectJournal;
use Bitrix\Disk\Internal\Service\Environment;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class DisableCloudAutoConnectCommandHandler
{
	private readonly Environment $environment;

	public function __construct(
		private readonly ?ConnectionGuard $guard = null,
		?Environment $environment = null,
	)
	{
		$this->environment = $environment ?? ServiceLocator::getInstance()->get(Environment::class);
	}

	public function __invoke(DisableCloudAutoConnectCommand $command): Result
	{
		if (!$this->environment->isCloudPortal())
		{
			return (new Result())->addError(new Error(
				'This operation is available only on a cloud portal.',
				'vibeoffice_cloud_only',
			));
		}

		$result = CloudAutoConnectJournal::disable($this->guard);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return $result->setData([
			'state' => 'disabled',
			'changed' => $result->getData()['changed'],
		]);
	}
}
