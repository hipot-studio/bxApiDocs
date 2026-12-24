<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Im\ExecutorPlanNotification;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorEffectRepository;

final class ExecutorPlanNotificationWorker
{
	private const TYPES = [ExecutorPlanPublisher::EFFECT_TYPE];
	private const LEASE_SECONDS = 120;
	private const BATCH_SIZE = 100;
	private const MAX_ATTEMPTS = 5;

	public function __construct(
		private readonly ExecutorPlanPublisher $publisher = new ExecutorPlanPublisher(),
		private readonly ExecutorPlanNotification $notification = new ExecutorPlanNotification(),
		private readonly ExecutorEffectRepository $effects = new ExecutorEffectRepository(),
	)
	{
	}

	public function run(): void
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$ids = $this->effects->findDueIds(new DateTime(), self::BATCH_SIZE, self::TYPES, currentPlansOnly: true);
			foreach ($ids as $id)
			{
				$this->process($id, new DateTime());
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function runOne(int $id, DateTime $now): void
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$this->process($id, $now);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function process(int $id, DateTime $now): void
	{
		$lease = DateTime::createFromTimestamp($now->getTimestamp() + self::LEASE_SECONDS);
		$claim = $this->effects->claim($id, $now, $lease, self::TYPES);
		if ($claim === null)
		{
			return;
		}

		$operation = $claim['operationId'];
		$token = $claim['leaseToken'];
		$parts = explode('|', $operation);
		if (count($parts) !== 4)
		{
			$this->effects->complete($id, $token, 'missing');

			return;
		}
		[$actor, $date, $revision, $kind] = $parts;
		$actorId = (int)$actor;
		$calendar = $this->publisher->calendar();

		try
		{
			$snapshot = null;
			if ($date >= $calendar->dateAt($now->getTimestamp()) && $calendar->isValidDate($date))
			{
				$planDate = new Date($date, 'Y-m-d');
				$reconciler = new ExecutorPlanReconciler($this->publisher);
				$current = $reconciler->current($actorId, $planDate);
				if ($current !== null && $current['effectId'] === $id && $current['revision'] === (int)$revision)
				{
					$snapshot = $reconciler->reconcile($actorId, $planDate);
				}
			}
		}
		catch (\Throwable $exception)
		{
			ExecutorEffectLog::failure($operation, $exception::class);
			if ($claim['attempts'] >= self::MAX_ATTEMPTS)
			{
				$this->effects->complete($id, $token, 'failed');
			}
			else
			{
				$this->effects->retry($id, $token, DateTime::createFromTimestamp($now->getTimestamp() + 60));
			}

			return;
		}

		if ($snapshot === null || $snapshot['effectId'] !== $id || $snapshot['revision'] !== (int)$revision)
		{
			$this->effects->complete($id, $token, 'skipped');

			return;
		}

		// Do not reclaim a send in progress: its outcome may be unknown after a crash.
		if (!$this->effects->beginPlanSend($id, $token))
		{
			return;
		}

		try
		{
			$sent = $this->notification->send($actorId, $date, (int)$revision, $kind, $snapshot['count']);
		}
		catch (\Throwable $exception)
		{
			$this->effects->finishPlanSend($id, $token, 'unknown');
			ExecutorEffectLog::failure($operation, $exception::class);

			return;
		}

		if ($sent)
		{
			$this->effects->finishPlanSend($id, $token, 'done');

			return;
		}

		ExecutorEffectLog::failure($operation, 'IM rejected the notification');
		$retryAt = $claim['attempts'] < self::MAX_ATTEMPTS
			? DateTime::createFromTimestamp($now->getTimestamp() + 60)
			: null
		;
		$this->effects->finishPlanSend($id, $token, 'failed', $retryAt);
	}
}
