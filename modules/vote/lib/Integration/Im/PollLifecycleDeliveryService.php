<?php

declare(strict_types=1);

namespace Bitrix\Vote\Integration\Im;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Security\Random;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vote\Model\ImPollOperationTable;
use Bitrix\Vote\Model\ImPollStateTable;
use Bitrix\Vote\VoteTable;

final class PollLifecycleDeliveryService
{
	/** @internal Key of the SEND_FAILED custom data that holds the exception thrown while sending. */
	public const FAILURE_KEY = 'exception';

	/** @param \Closure(string, int, int): Result|null $sendMessage Optional transport. */
	public function __construct(private readonly ?\Closure $sendMessage = null)
	{
	}

	public function deliver(int $voteId, string $operationId): Result
	{
		$primary = ['VOTE_ID' => $voteId, 'OPERATION_ID' => $operationId];
		$expected = null;
		try
		{
			$expected = PollStateService::onMaster(
				static fn(): array|false => ImPollOperationTable::getByPrimary($primary)->fetch(),
			);
			$claim = $this->claim($voteId, $operationId);
		}
		catch (\Throwable $exception)
		{
			$this->recordFailure($primary, null, $expected ?: null);

			return (new Result())->addError(
				new Error('Poll delivery claim failed', 'CLAIM_FAILED', [self::FAILURE_KEY => $exception]),
			);
		}
		if ($claim === null)
		{
			return new Result();
		}
		$failure = null;
		try
		{
			$sent = $this->sendMessage !== null
				? ($this->sendMessage)($claim['ACTION'], $voteId, $claim['sourceMessageId'])
				: $this->send($claim['ACTION'], $voteId, $claim['sourceMessageId']);
			$messageId = $sent instanceof Result ? (int)($sent->getData()['messageId'] ?? 0) : 0;
			if (!$sent instanceof Result || !$sent->isSuccess() || $messageId <= 0)
			{
				throw new \RuntimeException('Message send failed');
			}
		}
		catch (\Throwable $exception)
		{
			$failure = $exception;
		}
		if ($failure !== null)
		{
			$this->recordFailure($primary, $claim['CLAIM_TOKEN']);

			return (new Result())->addError(
				new Error('Message send failed', 'SEND_FAILED', [self::FAILURE_KEY => $failure]),
			);
		}
		try
		{
			$applied = $this->withOperation($primary, function (?array $state, ?array $operation) use (
				$claim, $primary, $voteId, $messageId,
			): bool {
				if (!$this->matches($state, $operation, $claim['CLAIM_TOKEN']))
				{
					return false;
				}
				PollStateService::assertSuccess(ImPollOperationTable::update($primary, [
					'DELIVERY_STATUS' => ImPollOperationTable::DELIVERY_SENT,
					'IM_MESSAGE_ID' => $messageId,
					'ATTEMPTS' => (int)$operation['ATTEMPTS'] + 1,
					'NEXT_ATTEMPT' => null,
					'CLAIM_TOKEN' => null,
					'CLAIM_UNTIL' => null,
				]));
				if ($operation['ACTION'] !== 'resume')
				{
					PollStateService::assertSuccess(VoteTable::update($voteId, ['STOP_EVENT_HANDLED' => 1]));
				}

				return true;
			});
		}
		catch (\Throwable $exception)
		{
			$this->recordFailure($primary, $claim['CLAIM_TOKEN']);

			return (new Result())->addError(new Error(
				'Message delivery confirmation is unknown',
				'DELIVERY_UNKNOWN',
				[self::FAILURE_KEY => $exception],
			));
		}

		return (new Result())->setData($applied
			? ['deliveryStatus' => ImPollOperationTable::DELIVERY_SENT, 'messageId' => $messageId]
			: ['stale' => true]);
	}

	/** @internal The returned claim is committed before any transport call. */
	public function claim(int $voteId, string $operationId): ?array
	{
		PollStateService::assertDeliveryBoundary();

		return PollStateService::runWorkerTask(function () use ($voteId, $operationId): ?array {
			return PollStateService::onMaster(fn(): ?array => PollStateService::withRowTransaction($voteId,
				function () use ($voteId, $operationId): ?array {
					PollStateService::isEnabledAnew();
					$state = PollStateService::synchronizeMode($voteId);
					$primary = ['VOTE_ID' => $voteId, 'OPERATION_ID' => $operationId];
					$operation = $this->readOperation($primary);
					if ($operation === null || !in_array($operation['DELIVERY_STATUS'], [
						ImPollOperationTable::DELIVERY_PENDING, ImPollOperationTable::DELIVERY_CLAIMED,
					], true))
					{
						return null;
					}
					$messageId = PollStateService::getImMessageId($voteId);
					if (!$this->isCurrent($state, $operation) || $messageId === null)
					{
						PollStateService::assertSuccess(ImPollOperationTable::update($primary, [
							'DELIVERY_STATUS' => ImPollOperationTable::DELIVERY_CANCELLED, 'NEXT_ATTEMPT' => null,
							'CLAIM_TOKEN' => null, 'CLAIM_UNTIL' => null,
						]));

						return null;
					}
					if ($this->hasActiveLease($operation))
					{
						return null;
					}
					$hex = Random::getStringByCharsets(32, '0123456789abcdef');
					$token = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3)
						. '-8' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
					$fields = [
						'DELIVERY_STATUS' => ImPollOperationTable::DELIVERY_CLAIMED,
						'CLAIM_TOKEN' => $token, 'CLAIM_UNTIL' => (new DateTime())->add('60 seconds'),
					];
					PollStateService::assertSuccess(ImPollOperationTable::update($primary, $fields));

					return array_merge($this->readOperation($primary), ['sourceMessageId' => $messageId]);
				},
			));
		});
	}

	private function withOperation(array $primary, callable $action): mixed
	{
		return PollStateService::runWorkerTask(function () use ($primary, $action): mixed {
			return PollStateService::onMaster(fn(): mixed => PollStateService::withRowTransaction(
				(int)$primary['VOTE_ID'],
				function () use ($primary, $action): mixed {
					PollStateService::isEnabledAnew();
					$query = ImPollStateTable::query()->setSelect(['*'])->where('VOTE_ID', $primary['VOTE_ID']);
					$state = Application::getConnection()->query($query->getQuery() . ' FOR UPDATE')->fetch() ?: null;

					return $action($state, $this->readOperation($primary));
				},
			));
		});
	}

	private function readOperation(array $primary): ?array
	{
		$query = ImPollOperationTable::query()->setSelect(['*'])
			->where('VOTE_ID', $primary['VOTE_ID'])->where('OPERATION_ID', $primary['OPERATION_ID'])
		;

		return Application::getConnection()->query($query->getQuery() . ' FOR UPDATE')->fetch() ?: null;
	}

	private function isCurrent(?array $state, array $operation): bool
	{
		return $state !== null && $state['PROTOCOL_ENABLED'] === 'Y' && PollStateService::isEnabled()
			&& (int)$operation['RESULT_CYCLE'] === (int)$state['CYCLE_VERSION'];
	}

	private function matches(?array $state, ?array $operation, string $token): bool
	{
		return $operation !== null && $this->isCurrent($state, $operation)
			&& $operation['DELIVERY_STATUS'] === ImPollOperationTable::DELIVERY_CLAIMED
			&& $operation['CLAIM_TOKEN'] === $token;
	}

	private function hasActiveLease(array $operation): bool
	{
		return $operation['DELIVERY_STATUS'] === ImPollOperationTable::DELIVERY_CLAIMED
			&& $operation['CLAIM_TOKEN'] !== null && $operation['CLAIM_UNTIL'] instanceof DateTime
			&& $operation['CLAIM_UNTIL']->getTimestamp() > time();
	}

	private function send(string $action, int $voteId, int $messageId): Result
	{
		$handler = $action === 'resume'
			? new ImVoteResumeEventHandler($voteId, $messageId)
			: new ImVoteStopEventHandler($voteId, $messageId, $action === 'autoclose');

		return $handler->sendLifecycle();
	}

	private function sameAttempt(array $expected, array $operation): bool
	{
		foreach (['RESULT_CYCLE', 'DELIVERY_STATUS', 'CLAIM_TOKEN', 'ATTEMPTS'] as $field)
		{
			if ((string)$expected[$field] !== (string)$operation[$field])
			{
				return false;
			}
		}

		return true;
	}

	private function recordFailure(array $primary, ?string $token, ?array $expected = null): void
	{
		try
		{
			$this->withOperation($primary, function (?array $state, ?array $operation) use (
				$primary, $token, $expected,
			): void {
				if ($operation === null)
				{
					return;
				}
				if ($token === null && ($expected === null || !$this->sameAttempt($expected, $operation)))
				{
					return;
				}
				if (
					$token !== null
						? !$this->matches($state, $operation, $token)
						: (
							!in_array(
								$operation['DELIVERY_STATUS'],
								[ImPollOperationTable::DELIVERY_PENDING, ImPollOperationTable::DELIVERY_CLAIMED],
								true,
							)
							|| $this->hasActiveLease($operation)
						)
				)
				{
					return;
				}
				$attempts = (int)$operation['ATTEMPTS'];
				$delay = min(3600, 60 * (2 ** min($attempts, 6)));
				PollStateService::assertSuccess(ImPollOperationTable::update($primary, [
					'DELIVERY_STATUS' => ImPollOperationTable::DELIVERY_PENDING,
					'ATTEMPTS' => $attempts + 1, 'NEXT_ATTEMPT' => (new DateTime())->add($delay . ' seconds'),
					'CLAIM_TOKEN' => null, 'CLAIM_UNTIL' => null,
				]));
			});
		}
		catch (\Throwable)
		{
			// A bounded batch continues with other rows; a claimed row is eligible again after its lease.
		}
	}
}
