<?php

declare(strict_types=1);

namespace Bitrix\Vote\Integration\Im;

use Bitrix\Main\Result;
use Bitrix\Main\Security\Random;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vote\Attach;
use Bitrix\Vote\Attachment\ImMessageConnector;
use Bitrix\Vote\Model\ImPollOperationTable;
use Bitrix\Vote\Vote;
use Bitrix\Vote\VoteTable;
use Bitrix\Vote\Service\AttachedVoteFrontendFormatService;
use Bitrix\Vote\Integration\Pull\VoteChangesSender;

final class PollLifecycleService
{
	private readonly PollLifecycleDeliveryService $delivery;

	public function __construct(?PollLifecycleDeliveryService $delivery = null)
	{
		$this->delivery = $delivery ?? new PollLifecycleDeliveryService();
	}

	public function stop(
		Attach $attach,
		int $userId,
		?string $operationId = null,
		?int $expectedCycleVersion = null,
		string $actionUuid = '',
	): Result
	{
		return $this->execute($attach, $userId, 'stop', null, $operationId, $expectedCycleVersion, $actionUuid);
	}

	public function resume(
		Attach $attach,
		int $userId,
		?string $deadline = null,
		?string $operationId = null,
		?int $expectedCycleVersion = null,
		string $actionUuid = '',
	): Result
	{
		return $this->execute($attach, $userId, 'resume', $deadline, $operationId, $expectedCycleVersion, $actionUuid);
	}

	private function execute(
		Attach $attach,
		int $userId,
		string $action,
		?string $deadline,
		?string $operationId,
		?int $expectedCycleVersion,
		string $actionUuid,
	): Result
	{
		if (($operationId !== null && !preg_match(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $operationId,
		)) || ($expectedCycleVersion !== null && $expectedCycleVersion < 0))
		{
			return $this->error('POLL_OPERATION_INVALID', 'Invalid poll operation parameters');
		}
		$operationId = $operationId === null ? null : strtolower($operationId);
		$voteId = (int)$attach->getVoteId();
		if ($action === 'resume' && $deadline !== null && PollStateService::isEnabled())
		{
			// The deadline of the resumed poll is scheduled under the poll lock.
			PollStateService::prepareAutocloseQueue();
		}
		try
		{
			$plan = PollStateService::withTransition($voteId, function () use (
				$attach, $userId, $action, $deadline, $operationId, $expectedCycleVersion, $voteId,
			): array {
				$fresh = PollStateService::freshAttach((int)$attach->getAttachId());
				if ($fresh->getModuleId() !== 'im' || !$fresh->getConnector() instanceof ImMessageConnector
					|| (int)$fresh->getEntityId() <= 0 || (int)$fresh->getVoteId() !== $voteId
					|| (int)$fresh['AUTHOR_ID'] !== $userId || !$fresh->canEdit($userId))
				{
					return ['error' => $this->error('ACCESS_DENIED', 'Access denied')];
				}
				$parsed = PollResumeDeadline::canonicalize($deadline);
				if (!$parsed->isSuccess())
				{
					return ['error' => $parsed];
				}
				$requestHash = hash('sha256', serialize([
					$action, $parsed->getData()['canonical'], $userId, $expectedCycleVersion,
				]));
				$state = PollStateService::synchronizeMode($voteId);
				$existing = $operationId === null ? false : ImPollOperationTable::getByPrimary([
					'VOTE_ID' => $voteId, 'OPERATION_ID' => $operationId,
				])->fetch();
				if ($existing)
				{
					return hash_equals($existing['REQUEST_HASH'], $requestHash)
						? ['operation' => $existing, 'replayed' => true]
						: ['error' => $this->error('POLL_OPERATION_CONFLICT', 'The operation parameters have changed')];
				}
				if ($action === 'stop' && $operationId === null && $expectedCycleVersion === null
					&& Vote::isStoppedByDeadlineById($voteId))
				{
					return ['stoppedByDeadline' => true];
				}
				if ($state === null || $state['PROTOCOL_ENABLED'] !== 'Y')
				{
					return ['error' => $this->error('POLL_LIFECYCLE_DISABLED', 'Poll lifecycle is disabled')];
				}
				if ($expectedCycleVersion !== null && $expectedCycleVersion !== (int)$state['CYCLE_VERSION'])
				{
					return ['error' => $this->error('POLL_CYCLE_CONFLICT', 'The poll cycle has changed')];
				}
				$now = new DateTime();
				$poll = VoteTable::getByPrimary($voteId)->fetch();
				$finished = $poll['DATE_END']->getTimestamp() <= $now->getTimestamp();
				$deadlineStop = $action === 'stop' && $poll['DEADLINE'] instanceof DateTime
					&& $poll['DEADLINE_STOPPED_AT'] === null
					&& $poll['DEADLINE']->getTimestamp() <= $now->getTimestamp()
					&& $poll['DATE_END']->getTimestamp() === $poll['DEADLINE']->getTimestamp();
				if (($action === 'stop' && $finished && !$deadlineStop) || ($action === 'resume' && !$finished))
				{
					return ['error' => $this->error('POLL_STATE_CONFLICT', 'The poll state has changed')];
				}
				$moment = $parsed->getData()['deadline'];
				$valid = PollResumeDeadline::validate($moment, $now);
				if (!$valid->isSuccess())
				{
					return ['error' => $valid];
				}
				$fields = $action === 'stop' ? ['DATE_END' => $now] : [
					'DATE_END' => $moment ?? (clone $now)->add(ImVote::OPEN_DATE_END_INTERVAL),
					'DEADLINE' => $moment, 'DEADLINE_STOPPED_AT' => null, 'STOP_EVENT_HANDLED' => 0,
				];
				if ($deadlineStop)
				{
					$fields['DEADLINE'] = null;
				}
				PollStateService::assertSuccess(VoteTable::update($voteId, $fields));
				$updated = PollStateService::advance($voteId, true);
				$operation = [
					'VOTE_ID' => $voteId, 'OPERATION_ID' => $operationId ?? $this->generateOperationId(),
					'ACTOR_ID' => $userId, 'ACTION' => $action,
					'EXPECTED_CYCLE' => (int)$state['CYCLE_VERSION'],
					'RESULT_CYCLE' => (int)$updated['CYCLE_VERSION'],
					'RESULT_REVISION' => (int)$updated['STATE_VERSION'],
					'REQUEST_HASH' => $requestHash, 'DEADLINE' => $moment,
					'DELIVERY_STATUS' => ImPollOperationTable::DELIVERY_PENDING,
					'NEXT_ATTEMPT' => clone $now, 'CREATED_AT' => clone $now,
				];
				if ($action === 'resume' && $moment !== null)
				{
					PollStateService::assertSuccess((new Autoclose\PollAutocloseService())->scheduleWithCycle(
						$voteId,
						(int)PollStateService::getImMessageId($voteId),
						$moment,
						(int)$updated['CYCLE_VERSION'],
					));
				}
				PollStateService::assertSuccess(ImPollOperationTable::add($operation));

				return ['operation' => $operation, 'replayed' => false];
			});
		}
		catch (\Throwable $exception)
		{
			(new Vote($voteId))->clearCache();
			if (PollStateService::isLockBusy($exception))
			{
				throw $exception;
			}

			return $this->error('POLL_OPERATION_FAILED', 'The poll operation failed');
		}

		return PollStateService::onMaster(function () use (
			$plan, $attach, $userId, $voteId, $action, $actionUuid,
		): Result {
			if (isset($plan['error']))
			{
				$code = $plan['error']->getErrors()[0]->getCode() ?? null;
				if (!in_array($code, [
					'POLL_OPERATION_CONFLICT', 'POLL_LIFECYCLE_DISABLED', 'POLL_CYCLE_CONFLICT', 'POLL_STATE_CONFLICT',
				], true))
				{
					return $plan['error'];
				}
			}
			try
			{
				$fresh = PollStateService::readAttach((int)$attach->getAttachId());
			}
			catch (\Throwable)
			{
				$fresh = null;
			}
			if (isset($plan['error']))
			{
				$error = $plan['error']->getErrors()[0] ?? null;

				return $error === null ? $plan['error'] : PollStateService::error((string)$error->getCode(), $fresh);
			}
			if (isset($plan['stoppedByDeadline']))
			{
				return (new Result())->setData([
					'attach' => $this->formatCommitted($fresh, $userId),
					'isStoppedByDeadline' => true,
				]);
			}
			$operation = $plan['operation'];
			PollLifecycleDeliveryAgent::wakeAfterCommit();
			$state = \Bitrix\Vote\Model\ImPollStateTable::getByPrimary($voteId)->fetch() ?: null;
			if ($state !== null && $state['PROTOCOL_ENABLED'] === 'Y')
			{
				$this->deliverCommitted($voteId, $operation['OPERATION_ID']);
				$operation = ImPollOperationTable::getByPrimary([
					'VOTE_ID' => $voteId, 'OPERATION_ID' => $operation['OPERATION_ID'],
				])->fetch() ?: $operation;
			}
			if (!$plan['replayed'] && $fresh !== null)
			{
				try
				{
					$sender = new VoteChangesSender();
					if ($action === 'stop')
					{
						$sender->sendStop($voteId, (int)$fresh->getEntityId(), $actionUuid);
					}
					else
					{
						$sender->sendResume($voteId, (int)$fresh->getEntityId(), $actionUuid);
					}
				}
				catch (\Throwable)
				{
					// Pull delivery cannot roll back a committed transition.
				}
			}

			return $this->success($fresh, $state, $operation, $plan['replayed']);
		});
	}

	/**
	 * The committed operation stays applied when the poll lock is lost on its delivery: the pending message
	 * is left to the delivery agent.
	 */
	private function deliverCommitted(int $voteId, string $operationId): void
	{
		try
		{
			$this->delivery->deliver($voteId, $operationId);
		}
		catch (\Throwable)
		{
			// Delivery cannot turn a committed transition into a failed mutation.
		}
	}

	private function success(?Attach $attach, ?array $state, array $operation, bool $replayed): Result
	{
		return (new Result())->setData([
			'attach' => $this->formatCommitted($attach, (int)$operation['ACTOR_ID']),
			'isStoppedByDeadline' => Vote::isStoppedByDeadlineById((int)$operation['VOTE_ID']),
			'operation' => [
				'id' => $operation['OPERATION_ID'],
				'applied' => true,
				'replayed' => $replayed,
				'resultCycleVersion' => (int)$operation['RESULT_CYCLE'],
				'resultStateVersion' => (int)$operation['RESULT_REVISION'],
				'deliveryStatus' => $operation['DELIVERY_STATUS'],
			],
		]);
	}

	private function formatCommitted(?Attach $attach, int $userId): array
	{
		try
		{
			return $attach === null ? [] : (new AttachedVoteFrontendFormatService())->format($attach, $userId);
		}
		catch (\Throwable)
		{
			return [];
		}
	}

	private function error(string $code, string $message, ?Attach $attach = null, ?array $state = null): Result
	{
		return PollStateService::error($code, $attach, $state);
	}

	private function generateOperationId(): string
	{
		$hex = Random::getStringByAlphabet(32, '0123456789abcdef');

		return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . '4' . substr($hex, 13, 3)
			. '-' . '8' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
	}
}
