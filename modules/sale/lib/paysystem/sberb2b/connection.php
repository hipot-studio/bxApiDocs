<?php

namespace Bitrix\Sale\PaySystem\SberB2b;

use Bitrix\Main;
use Bitrix\Sale\PaySystem\Manager;
use Bitrix\Sale\PaySystem\Polling\AgentRegistry;
use Bitrix\Sale\PaySystem\Polling\ExternalPaymentRepository;

/**
 * Disconnection of the Sber B2B account on the sale side.
 * The caller removes the Sber Business ID authorization itself via AccountSberB2b::removeAuth().
 */
final class Connection
{
	public const ACTION_FILE = 'sberb2b';

	public function __construct(
		private readonly ExternalPaymentRepository $repository = new ExternalPaymentRepository(),
		private readonly AgentRegistry $agentRegistry = new AgentRegistry(),
	)
	{
	}

	/**
	 * Deactivates Sber B2B pay systems and stops polling of the issued links.
	 * Payments by the issued links are no longer marked as paid automatically.
	 * The poll agent is removed when no other pay system has payments to poll.
	 */
	public function disconnect(): Main\Result
	{
		$result = new Main\Result();

		$paySystemIds = [];
		$paySystems = Manager::getList([
			'select' => ['ID', 'ACTIVE'],
			'filter' => [
				'=ACTION_FILE' => self::ACTION_FILE,
			],
		]);
		while ($paySystem = $paySystems->fetch())
		{
			$paySystemId = (int)$paySystem['ID'];
			$paySystemIds[] = $paySystemId;
			if ($paySystem['ACTIVE'] !== 'Y')
			{
				continue;
			}

			$updateResult = Manager::update($paySystemId, ['ACTIVE' => 'N']);
			if (!$updateResult->isSuccess())
			{
				$result->addErrors($updateResult->getErrors());
			}
		}

		$this->repository->closeByPaySystems($paySystemIds);
		$this->agentRegistry->unregisterIfIdle();

		return $result;
	}
}
