<?php

namespace Bitrix\Sale\PaySystem\Polling;

use Bitrix\Main;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Bitrix\Sale\Order;
use Bitrix\Sale\Payment;
use Bitrix\Sale\PaySystem\Logger;
use Bitrix\Sale\PaySystem\Manager;
use Bitrix\Sale\Registry;

/**
 * Agent that polls the status of external payments for pay systems that send no callbacks.
 * Each run checks a limited batch of due records, the longest waiting first. An unpaid record is checked
 * every 5 minutes, a paid one hourly until it expires, to catch repeated payments.
 * A record whose payment can no longer be paid by it (the payment or its pay system is removed, the pay system
 * is changed, the order is canceled, the payment currency differs from the record) is closed without a check.
 * A record of a pay system whose handler does not implement IPollable is closed as well.
 * The check goes through Service::check(), and its errors are classified by PollError: a stop error skips
 * the other records of the pay system until the next run and keeps the record unchanged; a retry-after error
 * pauses polling of all records of the pay system for the requested time, which is never shortened;
 * MAX_CONSECUTIVE_ERRORS unavailability errors in a row stop the batch, so an unavailable service does not hold
 * the agent for the timeout of every record.
 * Other check errors concern a single record and are not counted. A failed check postpones the record
 * with an exponential delay.
 * The check result is applied to the stored state of the record: a record closed during the check stays closed.
 * A record is polled under the lock of its payment, and a record locked by another process is skipped
 * until the next run. An expired record is checked once more before it is marked as expired, so a payment made
 * after the last check is not lost; a failed final check keeps the record to be retried.
 */
class Agent
{
	public const BATCH_SIZE = 50;
	public const UNPAID_INTERVAL = 300;
	public const PAID_INTERVAL = 3600;
	public const MAX_DELAY = 3600;

	private const MAX_JITTER = 60;
	private const MAX_CONSECUTIVE_ERRORS = 3;
	private const MAX_BACKOFF_POWER = 10;

	private const MODULE_ID = 'sale';
	private const COOLDOWN_OPTION = 'pay_system_poll_cooldown';

	private const POLL_SKIPPED = 'skipped';
	private const POLL_BUSY = 'busy';
	private const POLL_SUCCESS = 'success';
	private const POLL_FAILED = 'failed';
	private const POLL_UNAVAILABLE = 'unavailable';
	private const POLL_STOP = 'stop';

	/** @var array<int, int> Timestamps until which the records of a pay system are not polled, by pay system. */
	private array $cooldowns = [];

	public function __construct(
		private readonly ExternalPaymentRepository $repository = new ExternalPaymentRepository(),
	)
	{
	}

	public static function run(): string
	{
		return (new self())->execute();
	}

	/**
	 * @return string The agent name: the agent stays registered while idle. Removing it when no records are polled
	 *   would race with a record registered meanwhile (AddAgent finds the agent that is about to be deleted),
	 *   so the agent is removed only by AgentRegistry::unregister() or unregisterIfIdle() of a pay system.
	 */
	public function execute(): string
	{
		if (!$this->repository->hasPollable())
		{
			return AgentRegistry::AGENT_NAME;
		}

		$now = $this->getNow();
		$this->cooldowns = $this->getActiveCooldowns($now);

		$consecutiveErrors = 0;
		$stoppedPaySystemIds = [];
		foreach ($this->repository->findDue($now, self::BATCH_SIZE, array_keys($this->cooldowns)) as $item)
		{
			// A pause requested during this run applies to the rest of the batch.
			if (isset($stoppedPaySystemIds[$item->paySystemId]) || $this->isCoolingDown($item->paySystemId, $now))
			{
				continue;
			}

			$status = $this->poll($item, $now);
			if ($status === self::POLL_STOP)
			{
				// The stopped pay system waits for the next run; the records of other pay systems are still polled.
				$stoppedPaySystemIds[$item->paySystemId] = true;

				continue;
			}

			if ($status === self::POLL_SUCCESS)
			{
				$consecutiveErrors = 0;
			}
			elseif ($status === self::POLL_UNAVAILABLE && ++$consecutiveErrors >= self::MAX_CONSECUTIVE_ERRORS)
			{
				break;
			}
		}

		return AgentRegistry::AGENT_NAME;
	}

	/**
	 * @return string One of the POLL_* constants; POLL_STOP when the other records of the pay system must wait,
	 * POLL_BUSY when the record is locked by another process and is left unchanged.
	 */
	private function poll(ExternalPayment $item, DateTime $now): string
	{
		if (!$this->lockPayment($item->paymentId))
		{
			return self::POLL_BUSY;
		}

		try
		{
			return $this->pollLocked($item, $now);
		}
		finally
		{
			$this->unlockPayment($item->paymentId);
		}
	}

	private function pollLocked(ExternalPayment $item, DateTime $now): string
	{
		$payment = $this->loadPayment($item);
		$isExpired = $item->isExpired($now);

		if ($payment === null || (int)$payment->getPaymentSystemId() !== $item->paySystemId)
		{
			if ($isExpired)
			{
				$this->getHandler($item->paySystemId)?->onExternalPaymentExpired($item, $payment);
				$this->save($item->with(['state' => ExternalPayment::STATE_EXPIRED]));
			}
			else
			{
				$this->save($item->with(['state' => ExternalPayment::STATE_CLOSED]));
			}

			return self::POLL_SKIPPED;
		}

		if (!$this->canBePolled($item, $payment))
		{
			$this->save($item->with(['state' => ExternalPayment::STATE_CLOSED]));

			return self::POLL_SKIPPED;
		}

		$handler = $this->getHandler($item->paySystemId);
		if ($handler === null)
		{
			Logger::addError(
				__CLASS__ . ': handler of pay system ' . $item->paySystemId . ' does not implement '
				. IPollable::class . ', external payment ' . $item->id . ' is closed.'
			);
			$this->save($item->with(['state' => ExternalPayment::STATE_CLOSED]));

			return self::POLL_SKIPPED;
		}

		$checkResult = $this->checkPayment($payment);
		// The check may wait long for the external system, so the delays after it are counted from the response time.
		$responseTime = $this->getNow();

		$current = $this->repository->findById((int)$item->id);
		if ($current === null || !$current->isPollable())
		{
			if ($current !== null)
			{
				$this->saveClosed($current, $handler->applyPollResult($current, $payment, $checkResult));
			}

			return $this->getCheckStatus($checkResult);
		}

		$current = $handler->applyPollResult($current, $payment, $checkResult);

		if ($checkResult->isSuccess())
		{
			if ($isExpired)
			{
				$handler->onExternalPaymentExpired($current, $payment);
				$this->save($current->with(['state' => ExternalPayment::STATE_EXPIRED]));

				return self::POLL_SUCCESS;
			}

			$interval = $current->state === ExternalPayment::STATE_PAID ? self::PAID_INTERVAL : self::UNPAID_INTERVAL;
			$this->save($current->with([
				'failCount' => 0,
				'nextCheck' => $this->shift($responseTime, $interval + $this->getJitter()),
			]));

			return self::POLL_SUCCESS;
		}

		$status = $this->getCheckStatus($checkResult);
		if ($status === self::POLL_STOP)
		{
			return $status;
		}

		$retryAfter = PollError::getRetryAfter($checkResult);
		if ($retryAfter !== null)
		{
			$cooldown = $retryAfter > 0 ? $retryAfter : self::UNPAID_INTERVAL;
			$this->setCooldown($current->paySystemId, $responseTime->getTimestamp() + $cooldown, $responseTime);
		}

		$this->save($current->with([
			'failCount' => $current->failCount + 1,
			'nextCheck' => $this->shift($responseTime, $this->getDelay($current->failCount, (int)$retryAfter)),
		]));

		return $status;
	}

	/**
	 * A payment is polled while its pay system exists, its order is not canceled and its currency is the currency
	 * of the record: otherwise the check fails on every run.
	 */
	private function canBePolled(ExternalPayment $item, Payment $payment): bool
	{
		if ($payment->getPaySystem() === null || $payment->getCurrency() !== $item->currency)
		{
			return false;
		}

		$order = $payment->getOrder();

		return !($order && $order->isCanceled());
	}

	/**
	 * Keeps the details applied by the handler to a record closed during the check, without returning
	 * the record to polling.
	 */
	private function saveClosed(ExternalPayment $stored, ExternalPayment $applied): void
	{
		if ($applied->data !== $stored->data)
		{
			$this->save($applied->with(['state' => $stored->state]));
		}
	}

	/**
	 * @return string POLL_SUCCESS, POLL_STOP for the errors that stop polling of the pay system, POLL_UNAVAILABLE
	 * for the errors of an unavailable service, POLL_FAILED for the other errors.
	 */
	private function getCheckStatus(Main\Result $checkResult): string
	{
		if ($checkResult->isSuccess())
		{
			return self::POLL_SUCCESS;
		}

		if (PollError::isStop($checkResult))
		{
			return self::POLL_STOP;
		}

		return PollError::isUnavailable($checkResult) ? self::POLL_UNAVAILABLE : self::POLL_FAILED;
	}

	/**
	 * The exponential backoff is limited by MAX_DELAY, the delay requested by the external system is not.
	 */
	private function getDelay(int $failCount, int $retryAfter): int
	{
		$backoff = self::UNPAID_INTERVAL * (2 ** min($failCount, self::MAX_BACKOFF_POWER));

		return max($retryAfter, min(self::MAX_DELAY, $backoff));
	}

	private function shift(DateTime $now, int $seconds): DateTime
	{
		return DateTime::createFromTimestamp($now->getTimestamp() + $seconds);
	}

	private function save(ExternalPayment $item): void
	{
		$result = $this->repository->save($item);
		if (!$result->isSuccess())
		{
			Logger::addError(__CLASS__ . ': ' . implode('; ', $result->getErrorMessages()));
		}
	}

	private function isCoolingDown(int $paySystemId, DateTime $now): bool
	{
		return ($this->cooldowns[$paySystemId] ?? 0) > $now->getTimestamp();
	}

	/**
	 * @return array<int, int>
	 */
	private function getActiveCooldowns(DateTime $now): array
	{
		return array_filter(
			$this->getCooldowns(),
			static fn(int $until): bool => $until > $now->getTimestamp(),
		);
	}

	private function setCooldown(int $paySystemId, int $until, DateTime $now): void
	{
		$this->cooldowns = $this->getActiveCooldowns($now);
		$this->cooldowns[$paySystemId] = max($until, $this->cooldowns[$paySystemId] ?? 0);
		$this->saveCooldowns($this->cooldowns);
	}

	protected function loadPayment(ExternalPayment $item): ?Payment
	{
		$registry = Registry::getInstance(Registry::REGISTRY_TYPE_ORDER);

		/** @var Payment $paymentClass */
		$paymentClass = $registry->getPaymentClassName();
		$row = $paymentClass::getList([
			'select' => ['ORDER_ID'],
			'filter' => [
				'=ID' => $item->paymentId,
			],
			'limit' => 1,
		])->fetch();
		if (!$row)
		{
			return null;
		}

		/** @var Order $orderClass */
		$orderClass = $registry->getOrderClassName();
		$order = $orderClass::load((int)$row['ORDER_ID']);
		$payment = $order?->getPaymentCollection()->getItemById($item->paymentId);

		return $payment instanceof Payment ? $payment : null;
	}

	protected function getHandler(int $paySystemId): ?IPollable
	{
		return Manager::getObjectById($paySystemId)?->getPollableHandler();
	}

	/**
	 * Checks the payment through its pay system: a found payment is marked as paid and the order is saved.
	 * The lock kept by the pay system check until the save is released here: the save is done, and the agent
	 * process may run long after the poll.
	 */
	protected function checkPayment(Payment $payment): Main\Result
	{
		$service = $payment->getPaySystem();
		if ($service === null)
		{
			return (new Main\Result())->addError(new Main\Error('Pay system of the payment is not found.'));
		}

		try
		{
			return $service->check($payment);
		}
		finally
		{
			PaymentLock::releaseHeld((int)$payment->getId());
		}
	}

	protected function lockPayment(int $paymentId): bool
	{
		return PaymentLock::acquire($paymentId);
	}

	protected function unlockPayment(int $paymentId): void
	{
		PaymentLock::release($paymentId);
	}

	protected function getJitter(): int
	{
		return random_int(0, self::MAX_JITTER);
	}

	protected function getNow(): DateTime
	{
		return new DateTime();
	}

	/**
	 * @return array<int, int> Unix timestamps until which the records of a pay system are not polled,
	 *   by pay system.
	 */
	protected function getCooldowns(): array
	{
		$value = Option::get(self::MODULE_ID, self::COOLDOWN_OPTION, '');
		if ($value === '')
		{
			return [];
		}

		try
		{
			$decoded = Json::decode($value);
		}
		catch (Main\ArgumentException)
		{
			return [];
		}

		$cooldowns = [];
		foreach (is_array($decoded) ? $decoded : [] as $paySystemId => $until)
		{
			if ((int)$paySystemId > 0 && is_numeric($until))
			{
				$cooldowns[(int)$paySystemId] = (int)$until;
			}
		}

		return $cooldowns;
	}

	/**
	 * @param array<int, int> $cooldowns
	 */
	protected function saveCooldowns(array $cooldowns): void
	{
		if (empty($cooldowns))
		{
			Option::delete(self::MODULE_ID, ['name' => self::COOLDOWN_OPTION]);

			return;
		}

		Option::set(self::MODULE_ID, self::COOLDOWN_OPTION, Json::encode((object)$cooldowns));
	}
}
