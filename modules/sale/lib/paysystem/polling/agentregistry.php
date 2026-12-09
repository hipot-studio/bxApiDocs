<?php

namespace Bitrix\Sale\PaySystem\Polling;

/**
 * Registration of the agent that polls external payments.
 * The agent runs more often than a record is polled, so a record due between the runs waits
 * for the next run only, not for a whole poll interval.
 */
final class AgentRegistry
{
	public const AGENT_NAME = '\\Bitrix\\Sale\\PaySystem\\Polling\\Agent::run();';
	public const INTERVAL = 60;

	private const MODULE_ID = 'sale';

	public function __construct(
		private readonly ExternalPaymentRepository $repository = new ExternalPaymentRepository(),
	)
	{
	}

	public function register(): void
	{
		\CAgent::AddAgent(
			self::AGENT_NAME,
			self::MODULE_ID,
			'N',
			self::INTERVAL,
			'',
			'Y',
			'',
			100,
			false,
			false,
		);
	}

	public function unregister(): void
	{
		\CAgent::RemoveAgent(self::AGENT_NAME, self::MODULE_ID);
	}

	/**
	 * Removes the agent when no pay system has records to poll.
	 */
	public function unregisterIfIdle(): void
	{
		if (!$this->repository->hasPollable())
		{
			$this->unregister();
		}
	}

	public function isRegistered(): bool
	{
		$agent = \CAgent::GetList([], [
			'=NAME' => self::AGENT_NAME,
			'MODULE_ID' => self::MODULE_ID,
		])->Fetch();

		return (bool)$agent;
	}
}
