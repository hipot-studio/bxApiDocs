<?php

namespace Bitrix\Sign\Service\Sign\Wizard;

use Bitrix\Main;
use Bitrix\Sign\Operation\HandOut\Run;
use Bitrix\Sign\Repository\HandOut\HandOutRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\HandOut\DeliveryMethod;
use Bitrix\Sign\Type\HandOut\HandOutStatus;

class HandOutGateway
{
	private ?\Closure $runner;

	public function __construct(
		private readonly ?HandOutRepository $repository = null,
		?callable $runner = null,
	)
	{
		$this->runner = $runner !== null ? \Closure::fromCallable($runner) : null;
	}

	/** @param array<string, mixed> $operation */
	public function launch(array $operation): Main\Result
	{
		$repository = $this->repository ?? Container::instance()->getHandOutRepository();
		$handOutId = $repository->getIdByWizardOperationId((int)$operation['id']);
		if ($handOutId === null)
		{
			$result = $this->runner !== null
				? ($this->runner)($operation)
				: (new Run(
					createdById: (int)$operation['createdById'],
					templateIds: [],
					recipientIds: $operation['recipientIds'],
					deliveryMethods: [DeliveryMethod::Chat],
					documentIds: $operation['documentIds'],
					wizardOperationId: (int)$operation['id'],
				))->launch();
			if (!$result instanceof Main\Result)
			{
				return (new Main\Result())->addError(new Main\Error('Invalid hand-out launch result'));
			}
			if (!$result->isSuccess())
			{
				return $result;
			}
			$handOutId = (int)$result->getData()['operationId'];
		}
		else
		{
			$result = (new Main\Result())->setData(['operationId' => $handOutId]);
		}
		$handOut = $repository->getById($handOutId);
		if ($handOut === null)
		{
			return (new Main\Result())->addError(new Main\Error('Hand-out operation was not persisted'));
		}

		return $result->setData($result->getData() + [
			'completed' => $handOut->status !== HandOutStatus::Queued,
			'failed' => $handOut->status === HandOutStatus::Failed,
		]);
	}
}
