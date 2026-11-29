<?php

declare(strict_types=1);

namespace Bitrix\Vote\Integration\Im\Autoclose;

use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Message;
use Bitrix\Main\Application;
use Bitrix\Main\Diag\ExceptionHandlerLog;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Messenger\Entity\ProcessingParam\DelayParam;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\RecoverableMessageException;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Pull;
use Bitrix\Vote\AttachTable;
use Bitrix\Vote\Attachment\ImMessageConnector;
use Bitrix\Vote\Integration\Im\ImVoteStopEventHandler;
use Bitrix\Vote\Integration\Im\PollLifecycleDeliveryService;
use Bitrix\Vote\Integration\Im\PollStateService;
use Bitrix\Vote\Model\ImPollOperationTable;
use Bitrix\Vote\Integration\Pull\VoteChangesSender;
use Bitrix\Vote\Vote;
use Bitrix\Vote\VoteTable;

/**
 * Ends a chat poll by its deadline in the background: the task of the queue vote_poll_autoclose is handled once the
 * deadline comes, a failure is repeated by a new task of the next attempt.
 */
class PollAutocloseService
{
	public const QUEUE_ID = 'vote_poll_autoclose';
	public const MAX_ATTEMPTS = 6;

	public const ERROR_FEATURE_DISABLED = 'FEATURE_DISABLED';
	public const ERROR_INVALID_PARAMS = 'INVALID_PARAMS';
	public const ERROR_SCHEDULE_FAILED = 'SCHEDULE_FAILED';

	private const FIRST_RETRY_DELAY = 60;
	private const STAGE_STOP = 'stop';
	private const STAGE_MESSAGE = 'message';

	/**
	 * Puts the poll on the queue: the task is available from the deadline, at once if the deadline has passed.
	 */
	public function schedule(int $voteId, int $messageId, DateTime $deadline): Result
	{
		return $this->scheduleWithCycle($voteId, $messageId, $deadline);
	}

	/** @internal Initial enrollment owns the first scheduling, so publication cannot add a duplicate. */
	public function scheduleInitial(int $voteId, int $messageId, DateTime $deadline): Result
	{
		if (!$this->isEnabled())
		{
			return (new Result())->addError(new Error('Poll autoclose is disabled', self::ERROR_FEATURE_DISABLED));
		}
		if ($voteId <= 0 || $messageId <= 0)
		{
			return (new Result())->addError(new Error('Incorrect input params', self::ERROR_INVALID_PARAMS));
		}
		try
		{
			$state = PollStateService::synchronizeMode($voteId);
			if ($state === null)
			{
				throw new SystemException('The poll attachment was not found');
			}
		}
		catch (\Throwable $exception)
		{
			// A transport failure has already been logged by scheduleWithCycle.
			return (new Result())->addError(new Error('Poll autoclose is not scheduled', self::ERROR_SCHEDULE_FAILED));
		}

		return new Result();
	}

	/** @internal Schedules a versioned task while preserving the legacy schedule signature. */
	public function scheduleWithCycle(
		int $voteId,
		int $messageId,
		DateTime $deadline,
		?int $expectedCycleVersion = null,
	): Result
	{
		if (!$this->isEnabled())
		{
			return (new Result())->addError(new Error('Poll autoclose is disabled', self::ERROR_FEATURE_DISABLED));
		}

		if ($voteId <= 0 || $messageId <= 0)
		{
			return (new Result())->addError(new Error('Incorrect input params', self::ERROR_INVALID_PARAMS));
		}

		try
		{
			(new PollAutocloseMessage($voteId, $messageId, $deadline->getTimestamp(), 1, $expectedCycleVersion))
				->send(self::QUEUE_ID, [DelayParam::delayUntil($deadline)])
			;
		}
		catch (\Throwable $exception)
		{
			$this->writeToLog($exception);

			return (new Result())->addError(new Error('Poll autoclose is not scheduled', self::ERROR_SCHEDULE_FAILED));
		}

		return new Result();
	}

	/**
	 * The flag is read anew under the poll lock of each task, the mode of the poll is synchronized with it first.
	 *
	 * @throws RecoverableMessageException The deadline has not come yet.
	 * @throws \Throwable The next attempt is not queued.
	 */
	public function handle(PollAutocloseMessage $message): void
	{
		if ($message->voteId <= 0 || $message->messageId <= 0)
		{
			return;
		}
		$retried = false;
		$lockLost = false;
		try
		{
			$task = function () use ($message, &$retried, &$lockLost): bool {
				return $this->handleLocked($message, $retried, $lockLost);
			};
			$sendPull = PollStateService::runWorkerTask(
				static function () use ($task): bool {
					PollStateService::isEnabledAnew();

					return $task();
				},
			);
		}
		catch (SystemException $exception)
		{
			if (PollStateService::isLockBusy($exception))
			{
				throw new RecoverableMessageException('The poll transition is busy', retryDelay: 5);
			}

			throw $exception;
		}
		// Pull may lock a channel of a recipient, so it is sent after the poll lock.
		if ($sendPull)
		{
			try
			{
				$this->sendPullEvents();
			}
			catch (\Throwable $exception)
			{
				if (!$retried && !$lockLost)
				{
					$this->retry($message, self::STAGE_MESSAGE, $exception);
				}
			}
		}
		if ($lockLost)
		{
			throw new RecoverableMessageException('The poll transition is busy', retryDelay: 5);
		}
	}

	/**
	 * @param bool $lockLost Set when the poll lock is lost: the task is repeated as a busy one.
	 * @return bool Whether pull events of the poll are to be sent.
	 */
	private function handleLocked(PollAutocloseMessage $message, bool &$retried, bool &$lockLost): bool
	{
		$stage = self::STAGE_STOP;
		$notified = false;
		try
		{
			$plan = PollStateService::withTransition($message->voteId,
				fn(): ?array => $this->prepareAutocloseOperation($message),
			);
			if ($plan === null)
			{
				return false;
			}
			$stage = self::STAGE_MESSAGE;
			if ($plan['created'])
			{
				$this->notifyStopped($plan['chat'], $message->voteId, $message->messageId);
				$notified = true;
			}
			$operation = $plan['operation'];
			\Bitrix\Vote\Integration\Im\PollLifecycleDeliveryAgent::wakeAfterCommit();
			$result = $this->createLifecycleDeliveryService()->deliver($message->voteId, $operation['OPERATION_ID']);
			if (!$result->isSuccess())
			{
				$failure = $result->getErrors()[0]->getCustomData()[PollLifecycleDeliveryService::FAILURE_KEY] ?? null;

				throw $failure instanceof \Throwable
					? $failure : new SystemException(implode('; ', $result->getErrorMessages()));
			}
		}
		catch (RecoverableMessageException $exception)
		{
			throw $exception;
		}
		catch (\Throwable $exception)
		{
			if (PollStateService::isLockBusy($exception))
			{
				$lockLost = true;

				return $notified;
			}
			$this->retry($message, $stage, $exception);
			$retried = true;

			return $notified;
		}

		return true;
	}

	/** The mode, deadline, cycle and journal are checked under the same b_vote-first row owner. */
	private function prepareAutocloseOperation(PollAutocloseMessage $message): ?array
	{
		$state = PollStateService::synchronizeMode($message->voteId);
		if ($state === null || $state['PROTOCOL_ENABLED'] !== 'Y')
		{
			return null;
		}
		$poll = VoteTable::getByPrimary($message->voteId)->fetch();
		$deadline = $poll['DEADLINE'] ?? null;
		if (!$deadline instanceof DateTime || $deadline->getTimestamp() !== $message->deadline)
		{
			return null;
		}
		$operation = ImPollOperationTable::getList([
			'filter' => [
				'=VOTE_ID' => $message->voteId, '=ACTION' => 'autoclose',
				'=RESULT_CYCLE' => (int)$state['CYCLE_VERSION'], '=DEADLINE' => $deadline,
			],
			'limit' => 1,
		])->fetch();
		if ($operation)
		{
			if ($message->expectedCycleVersion !== null
				&& $message->expectedCycleVersion !== (int)$operation['EXPECTED_CYCLE'])
			{
				return null;
			}
		}
		elseif ($poll['DEADLINE_STOPPED_AT'] === null)
		{
			if (($message->expectedCycleVersion !== null
				&& $message->expectedCycleVersion !== (int)$state['CYCLE_VERSION'])
				|| $poll['DATE_END']->getTimestamp() !== $deadline->getTimestamp())
			{
				return null;
			}
			if ($message->deadline > time())
			{
				throw new RecoverableMessageException('The poll deadline has not come yet',
					retryDelay: $message->deadline - time(),
				);
			}
		}
		elseif ($message->expectedCycleVersion !== null || (int)$poll['STOP_EVENT_HANDLED'] === 1
			|| $poll['DATE_END']->getTimestamp() !== $poll['DEADLINE_STOPPED_AT']->getTimestamp())
		{
			return null;
		}
		$chat = $this->findPollChat($message->voteId, $message->messageId);
		if ($chat === null)
		{
			return null;
		}
		$created = false;
		if (!$operation)
		{
			$created = $poll['DEADLINE_STOPPED_AT'] === null;
			$updated = $state;
			if ($created)
			{
				if (!$this->closeByDeadline($message->voteId, $deadline))
				{
					return null;
				}
				$updated = PollStateService::advance($message->voteId, true);
			}
			$hash = hash('sha256', implode(':', [
				'autoclose', $message->voteId, $state['CYCLE_VERSION'], $message->deadline,
			]));
			$id = substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-5' . substr($hash, 13, 3)
				. '-8' . substr($hash, 17, 3) . '-' . substr($hash, 20, 12);
			$operation = [
				'VOTE_ID' => $message->voteId, 'OPERATION_ID' => $id, 'ACTOR_ID' => 0,
				'ACTION' => 'autoclose', 'REQUEST_HASH' => $hash,
				'EXPECTED_CYCLE' => (int)$state['CYCLE_VERSION'],
				'RESULT_CYCLE' => (int)$updated['CYCLE_VERSION'],
				'RESULT_REVISION' => (int)$updated['STATE_VERSION'], 'DEADLINE' => $deadline,
				'DELIVERY_STATUS' => ImPollOperationTable::DELIVERY_PENDING,
				'NEXT_ATTEMPT' => new DateTime(),
			];
			PollStateService::assertSuccess(ImPollOperationTable::add($operation));

		}

		return ['operation' => $operation, 'created' => $created, 'chat' => $chat];
	}

	private function closeByDeadline(int $voteId, DateTime $deadline): bool
	{
		try
		{
			$connection = Application::getConnection();
			$helper = $connection->getSqlHelper();
			$now = $helper->convertToDbDateTime(new DateTime());
			$connection->queryExecute(
				'UPDATE ' . VoteTable::getTableName()
				. ' SET DATE_END = ' . $now . ', DEADLINE_STOPPED_AT = ' . $now
				. ' WHERE ID = ' . $voteId . ' AND DEADLINE_STOPPED_AT IS NULL'
				. ' AND DEADLINE = ' . $helper->convertToDbDateTime($deadline) . ' AND DATE_END = DEADLINE',
			);

			return $connection->getAffectedRowsCount() === 1;
		}
		finally
		{
			Vote::clearCacheById($voteId);
		}
	}

	protected function createLifecycleDeliveryService(): PollLifecycleDeliveryService
	{
		return new PollLifecycleDeliveryService();
	}

	/**
	 * @deprecated The deadline message is sent by PollLifecycleDeliveryService, see createLifecycleDeliveryService().
	 */
	protected function createStopEventHandler(int $voteId, int $messageId): ImVoteStopEventHandler
	{
		return new ImVoteStopEventHandler($voteId, $messageId, true);
	}

	protected function createChangesSender(): VoteChangesSender
	{
		return new VoteChangesSender();
	}

	private function isEnabled(): bool
	{
		return PollStateService::isEnabled();
	}

	private function findPollChat(int $voteId, int $messageId): ?Chat
	{
		if (!Loader::includeModule('im'))
		{
			return null;
		}

		$attach = AttachTable::query()
			->setSelect(['ID'])
			->where('MODULE_ID', 'im')
			->where('ENTITY_TYPE', ImMessageConnector::className())
			->where('ENTITY_ID', $messageId)
			->where('OBJECT_ID', $voteId)
			->setLimit(1)
			->fetch()
		;
		if (!$attach)
		{
			return null;
		}

		$pollMessage = new Message($messageId);
		if ((int)$pollMessage->getId() <= 0)
		{
			return null;
		}

		$chat = $pollMessage->getChat();

		return (int)$chat->getChatId() > 0 ? $chat : null;
	}

	private function notifyStopped(Chat $chat, int $voteId, int $messageId): void
	{
		(new PollAutocloseAnalytics())->sendFinishedByDeadline($chat, $messageId);
		$this->createChangesSender()->sendStop($voteId, $messageId, '');
	}

	protected function sendPullEvents(): void
	{
		if (Loader::includeModule('pull'))
		{
			Pull\Event::send();
		}
	}

	private function retry(PollAutocloseMessage $message, string $stage, \Throwable $reason): void
	{
		if ($message->attempt >= self::MAX_ATTEMPTS)
		{
			$this->writeToLog(new SystemException(
				sprintf(
					'%s voteId=%d messageId=%d stage=%s attempt=%d/%d reason=%s',
					self::QUEUE_ID,
					$message->voteId,
					$message->messageId,
					$stage,
					$message->attempt,
					self::MAX_ATTEMPTS,
					$reason->getMessage(),
				),
				previous: $reason,
			));

			return;
		}

		$next = new PollAutocloseMessage(
			$message->voteId,
			$message->messageId,
			$message->deadline,
			$message->attempt + 1,
			$message->expectedCycleVersion,
		);
		$next->send(self::QUEUE_ID, [new DelayParam(self::FIRST_RETRY_DELAY * 2 ** ($message->attempt - 1))]);
	}

	private function writeToLog(\Throwable $exception): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog(
			$exception,
			ExceptionHandlerLog::CAUGHT_EXCEPTION,
		);
	}
}
