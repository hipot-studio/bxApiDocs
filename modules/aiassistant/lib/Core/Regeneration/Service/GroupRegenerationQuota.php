<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Regeneration\Service;

use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\Main\DI\ServiceLocator;

/** One accepted repeat per source message. An unresolved submission keeps its reservation. */
final class GroupRegenerationQuota
{
	public const PARAM_NAME = 'groupRegenerationQuota';
	public const RESERVATION_DTO_PARAM = 'groupRegenerationReservationId';

	/** A callback needs to distinguish this turn from an ordinary group turn. */
	public function hasContext(int $triggerMessageId, string $contextId, bool $includeAnswerVersions = true): bool
	{
		if ($includeAnswerVersions && $this->isVersionedMessage($triggerMessageId))
		{
			$attempt = $this->versions()->getChain($triggerMessageId)['currentAttempt'] ?? null;

			return $contextId !== '' && ($attempt['contextId'] ?? null) === $contextId;
		}

		$rawState = $this->paramsRepository->getMessageParams($triggerMessageId)[self::PARAM_NAME] ?? null;
		$state = self::state($rawState);

		return $contextId !== '' && (
			($state['reservation']['contextId'] ?? null) === $contextId
			|| ($state['confirmedContextId'] ?? null) === $contextId
		);
	}

	/** Persist the selected old answer before the request may reach the queue. */
	public function bindCandidate(string $reservationId, int $answerId, array $fileMessageIds): bool
	{
		$triggerId = self::triggerIdOf($reservationId);
		if ($triggerId === null || $answerId <= 0 || array_filter($fileMessageIds, static fn ($id) => !is_int($id) || $id <= 0))
		{
			return false;
		}
		if ($this->isVersionedMessage($triggerId))
		{
			$chain = $this->versions()->getChain($triggerId);

			return ($chain['currentAttempt']['id'] ?? null) === self::attemptIdOf($reservationId)
				&& ($chain['v1']['mainMessageId'] ?? null) === $answerId;
		}

		return $this->paramsRepository->transitionParam(
			$triggerId,
			null,
			self::PARAM_NAME,
			static function (mixed $rawState) use ($reservationId, $answerId, $fileMessageIds): ?array {
				$state = self::state($rawState);
				if (($state['reservation']['id'] ?? null) !== $reservationId)
				{
					return null;
				}
				$state['reservation']['candidate'] = [
					'answerId' => $answerId,
					'fileMessageIds' => array_values($fileMessageIds),
				];

				return ['value' => $state, 'result' => true];
			},
		) === true;
	}

	/** @return array{answerId:int,fileMessageIds:list<int>}|null */
	public function candidateForContext(int $triggerId, string $contextId): ?array
	{
		if ($this->isVersionedMessage($triggerId))
		{
			return null;
		}

		$state = self::state($this->paramsRepository->getMessageParams($triggerId)[self::PARAM_NAME] ?? null);
		if ($state['cleanupDone'] || $contextId === '')
		{
			return null;
		}
		$candidate = ($state['reservation']['contextId'] ?? null) === $contextId
			? ($state['reservation']['candidate'] ?? null)
			: ($state['confirmedContextId'] === $contextId ? $state['confirmedCandidate'] : null);

		return is_array($candidate)
			&& is_int($candidate['answerId'] ?? null)
			&& $candidate['answerId'] > 0
			&& is_array($candidate['fileMessageIds'] ?? null)
			&& array_is_list($candidate['fileMessageIds'])
			&& array_filter($candidate['fileMessageIds'], static fn ($id) => !is_int($id) || $id <= 0) === []
			? $candidate : null;
	}

	public function isCleanupDoneForContext(int $triggerId, string $contextId): bool
	{
		if ($this->isVersionedMessage($triggerId))
		{
			return true;
		}

		$state = self::state($this->paramsRepository->getMessageParams($triggerId)[self::PARAM_NAME] ?? null);

		return $contextId !== ''
			&& $state['confirmedContextId'] === $contextId
			&& $state['acceptedCount'] === 1
			&& $state['cleanupDone'];
	}

	public function markCleanupDoneForContext(int $triggerId, string $contextId): bool
	{
		if ($this->isVersionedMessage($triggerId))
		{
			return true;
		}

		return $this->paramsRepository->transitionParam(
			$triggerId,
			null,
			self::PARAM_NAME,
			static function (mixed $rawState) use ($contextId): ?array {
				$state = self::state($rawState);
				if ($state['confirmedContextId'] !== $contextId || $state['acceptedCount'] !== 1)
				{
					return null;
				}
				if ($state['cleanupDone'])
				{
					return ['result' => true];
				}
				$state['cleanupDone'] = true;

				return ['value' => $state, 'result' => true];
			},
		) === true;
	}

	/** Claim the limit event once, including when a callback confirms an uncertain submission. */
	public function claimLimitEventForContext(int $triggerId, string $contextId): ?int
	{
		if ($this->isVersionedMessage($triggerId))
		{
			return null;
		}

		if ($triggerId <= 0 || $contextId === '')
		{
			return null;
		}

		$result = $this->paramsRepository->transitionParam(
			$triggerId,
			null,
			self::PARAM_NAME,
			static function (mixed $rawState) use ($contextId): ?array {
				$state = self::state($rawState);
				$answerId = $state['confirmedCandidate']['answerId'] ?? null;
				if (
					$state['acceptedCount'] !== 1
					|| $state['confirmedContextId'] !== $contextId
					|| $state['limitEventClaimed']
					|| !is_int($answerId)
					|| $answerId <= 0
				)
				{
					return null;
				}

				$state['limitEventClaimed'] = true;

				return ['value' => $state, 'result' => $answerId];
			},
		);

		return is_int($result) ? $result : null;
	}

	public function __construct(
		private readonly MessageParamsRepository $paramsRepository,
		private ?AnswerVersionService $answerVersions = null,
	)
	{
	}

	public function reserve(int $chatId, int $triggerMessageId): ?string
	{
		if ($this->isVersionedMessage($triggerMessageId))
		{
			return null;
		}

		if ($chatId <= 0 || $triggerMessageId <= 0)
		{
			return null;
		}

		$reservationId = $triggerMessageId . ':' . bin2hex(random_bytes(16));
		$result = $this->paramsRepository->transitionParam(
			$triggerMessageId,
			$chatId,
			self::PARAM_NAME,
			function (mixed $rawState) use ($reservationId, $triggerMessageId): ?array {
				if ($this->isVersionedMessage($triggerMessageId))
				{
					return null;
				}
				$state = self::state($rawState);
				if ($state['acceptedCount'] > 0 || $state['reservation'] !== null)
				{
					return null;
				}

				$state['reservation'] = [
					'id' => $reservationId,
					'contextId' => null,
					'submissionStarted' => false,
				];

				return ['value' => $state, 'result' => $reservationId];
			},
		);

		return is_string($result) ? $result : null;
	}

	/** Bind before dispatch so a late callback can confirm an uncertain submission. */
	public function bindContextId(string $reservationId, string $contextId, bool $chatLockHeld = false): bool
	{
		$triggerMessageId = self::triggerIdOf($reservationId);
		if ($triggerMessageId === null || $contextId === '')
		{
			return false;
		}

		if ($this->isVersionedMessage($triggerMessageId))
		{
			return $this->versions()->bindAttempt($triggerMessageId, self::attemptIdOf($reservationId), $contextId, chatLockHeld: $chatLockHeld);
		}

		return $this->paramsRepository->transitionParam(
			$triggerMessageId,
			null,
			self::PARAM_NAME,
			static function (mixed $rawState) use ($reservationId, $contextId): ?array {
				$state = self::state($rawState);
				if ($state['acceptedCount'] > 0 || ($state['reservation']['id'] ?? null) !== $reservationId)
				{
					return null;
				}
				$boundContextId = $state['reservation']['contextId'] ?? null;
				if ($boundContextId === $contextId)
				{
					return ['result' => true];
				}
				if ($boundContextId !== null)
				{
					return null;
				}

				$state['reservation']['contextId'] = $contextId;

				return ['value' => $state, 'result' => true];
			},
		) === true;
	}

	/** Cross this boundary only immediately before the queue transport is called. */
	public function markSubmissionStarted(string $reservationId, string $contextId): bool
	{
		$triggerMessageId = self::triggerIdOf($reservationId);
		if ($triggerMessageId === null || $contextId === '')
		{
			return false;
		}

		if ($this->isVersionedMessage($triggerMessageId))
		{
			return $this->versions()->markAttemptSubmissionStarted(
				$triggerMessageId, self::attemptIdOf($reservationId), $contextId,
			);
		}

		return $this->paramsRepository->transitionParam(
			$triggerMessageId,
			null,
			self::PARAM_NAME,
			static function (mixed $rawState) use ($reservationId, $contextId): ?array {
				$state = self::state($rawState);
				if (
					$state['acceptedCount'] !== 0
					|| ($state['reservation']['id'] ?? null) !== $reservationId
					|| ($state['reservation']['contextId'] ?? null) !== $contextId
				)
				{
					return null;
				}
				if (($state['reservation']['submissionStarted'] ?? null) === true)
				{
					return ['result' => true];
				}

				$state['reservation']['submissionStarted'] = true;

				return ['value' => $state, 'result' => true];
			},
		) === true;
	}

	/** An exception before transport cannot consume the user's only repeat. */
	public function releaseIfNotSubmitted(string $reservationId): bool
	{
		$triggerMessageId = self::triggerIdOf($reservationId);
		if ($triggerMessageId === null)
		{
			return false;
		}

		if ($this->isVersionedMessage($triggerMessageId))
		{
			return $this->versions()->releaseAttemptIfNotSubmitted($triggerMessageId, self::attemptIdOf($reservationId));
		}

		return $this->paramsRepository->transitionParam(
			$triggerMessageId,
			null,
			self::PARAM_NAME,
			static function (mixed $rawState) use ($reservationId): ?array {
				$state = self::state($rawState);
				if (
					$state['acceptedCount'] !== 0
					|| ($state['reservation']['id'] ?? null) !== $reservationId
					|| ($state['reservation']['submissionStarted'] ?? null) !== false
				)
				{
					return null;
				}

				$state['reservation'] = null;

				return ['value' => $state, 'result' => true];
			},
		) === true;
	}

	/** Returns the accepted count; zero means that confirmation was not persisted. */
	public function confirm(string $reservationId): int
	{
		$triggerMessageId = self::triggerIdOf($reservationId);
		if ($triggerMessageId === null)
		{
			return 0;
		}

		if ($this->isVersionedMessage($triggerMessageId))
		{
			$attempt = $this->versions()->getChain($triggerMessageId)['currentAttempt'] ?? null;

			return ($attempt['id'] ?? null) === self::attemptIdOf($reservationId)
				? $this->confirmForContext($triggerMessageId, $attempt['contextId'] ?? '') : 0;
		}

		return (int)($this->paramsRepository->transitionParam(
			$triggerMessageId,
			null,
			self::PARAM_NAME,
			static fn (mixed $rawState): ?array => self::confirmation(self::state($rawState), $reservationId),
		) ?? 0);
	}

	/** A callback may prove acceptance after the original send returned unknown. */
	public function confirmForContext(int $triggerMessageId, string $contextId): int
	{
		if ($this->isVersionedMessage($triggerMessageId))
		{
			$attemptId = $this->versions()->getChain($triggerMessageId)['currentAttempt']['id'] ?? null;
			$confirmed = is_string($attemptId)
				&& $this->versions()->confirmAttempt($triggerMessageId, $attemptId, $contextId);
			if ($confirmed)
			{
				$this->versions()->emitAttemptAnalytics($triggerMessageId, $attemptId, 'accepted');
			}

			return $confirmed ? 1 : 0;
		}

		if ($triggerMessageId <= 0 || $contextId === '')
		{
			return 0;
		}

		return (int)($this->paramsRepository->transitionParam(
			$triggerMessageId,
			null,
			self::PARAM_NAME,
			static function (mixed $rawState) use ($contextId): ?array {
				$state = self::state($rawState);
				if ($state['acceptedCount'] > 0)
				{
					return $state['confirmedContextId'] === $contextId ? ['result' => 1] : null;
				}
				if (($state['reservation']['contextId'] ?? null) !== $contextId)
				{
					return null;
				}

				$reservationId = $state['reservation']['id'] ?? null;

				return is_string($reservationId) ? self::confirmation($state, $reservationId) : null;
			},
		) ?? 0);
	}

	/** Only a confirmed pre-start refusal may release the reservation. */
	public function release(string $reservationId): void
	{
		$triggerMessageId = self::triggerIdOf($reservationId);
		if ($triggerMessageId === null)
		{
			return;
		}

		if ($this->isVersionedMessage($triggerMessageId))
		{
			$this->versions()->markAttemptRefused($triggerMessageId, self::attemptIdOf($reservationId));

			return;
		}

		$this->paramsRepository->transitionParam(
			$triggerMessageId,
			null,
			self::PARAM_NAME,
			static function (mixed $rawState) use ($reservationId): ?array {
				$state = self::state($rawState);
				if ($state['acceptedCount'] > 0 || ($state['reservation']['id'] ?? null) !== $reservationId)
				{
					return null;
				}

				$state['reservation'] = null;

				return ['value' => $state, 'result' => true];
			},
		);
	}

	public function acceptedCount(int $triggerMessageId): int
	{
		if ($this->isVersionedMessage($triggerMessageId))
		{
			return ($this->versions()->getChain($triggerMessageId)['successful2'] ?? false) ? 1 : 0;
		}

		if ($triggerMessageId <= 0)
		{
			return 0;
		}

		$rawState = $this->paramsRepository->getMessageParams($triggerMessageId)[self::PARAM_NAME] ?? null;

		return self::state($rawState)['acceptedCount'];
	}

	public function hasAvailableSlot(int $triggerMessageId): bool
	{
		if ($this->isVersionedMessage($triggerMessageId))
		{
			$chain = $this->versions()->getChain($triggerMessageId);

			return $chain !== null && $this->versions()->getPermissions($chain, $chain['authorId'])['canRegenerate'];
		}

		if ($triggerMessageId <= 0)
		{
			return false;
		}

		$rawState = $this->paramsRepository->getMessageParams($triggerMessageId)[self::PARAM_NAME] ?? null;
		$state = self::state($rawState);

		return $state['acceptedCount'] === 0 && $state['reservation'] === null;
	}

	public function isVersionedMessage(int $messageId): bool
	{
		if ($messageId <= 0)
		{
			return false;
		}

		return $this->paramsRepository->hasAnswerVersionState($messageId);
	}

	/** @param list<int> $messageIds */
	public function hasVersionedMessages(array $messageIds): bool
	{
		$messageIds = array_values(array_unique(array_filter($messageIds, static fn(int $id): bool => $id > 0)));
		foreach ($this->paramsRepository->getMessagesParams($messageIds) as $params)
		{
			if (array_key_exists(MessageParamsRepository::ANSWER_VERSIONS, $params)
				|| array_key_exists(MessageParamsRepository::ANSWER_VERSION_REF, $params))
			{
				return true;
			}
		}

		return false;
	}

	private function versions(): AnswerVersionService
	{
		return $this->answerVersions ??= ServiceLocator::getInstance()->get(AnswerVersionService::class);
	}

	private static function attemptIdOf(string $reservationId): string
	{
		return substr($reservationId, strpos($reservationId, ':') + 1);
	}

	private static function triggerIdOf(string $reservationId): ?int
	{
		if (!preg_match('/^([1-9][0-9]*):[0-9a-f]{32}$/D', $reservationId, $matches))
		{
			return null;
		}

		$triggerMessageId = filter_var($matches[1], FILTER_VALIDATE_INT);

		return $triggerMessageId === false ? null : $triggerMessageId;
	}

	/** @return array{acceptedCount: int, reservation: ?array, confirmedReservationId: ?string, confirmedContextId: ?string, confirmedCandidate: ?array, cleanupDone: bool, limitEventClaimed: bool} */
	private static function state(mixed $rawState): array
	{
		return [
			'acceptedCount' => is_array($rawState) && (int)($rawState['acceptedCount'] ?? 0) > 0 ? 1 : 0,
			'reservation' => is_array($rawState) && is_array($rawState['reservation'] ?? null)
				? $rawState['reservation'] : null,
			'confirmedReservationId' => is_array($rawState) && is_string($rawState['confirmedReservationId'] ?? null)
				? $rawState['confirmedReservationId'] : null,
			'confirmedContextId' => is_array($rawState) && is_string($rawState['confirmedContextId'] ?? null)
				? $rawState['confirmedContextId'] : null,
			'confirmedCandidate' => is_array($rawState) && is_array($rawState['confirmedCandidate'] ?? null)
				? $rawState['confirmedCandidate'] : null,
			'cleanupDone' => is_array($rawState) && ($rawState['cleanupDone'] ?? false) === true,
			'limitEventClaimed' => is_array($rawState) && ($rawState['limitEventClaimed'] ?? false) === true,
		];
	}

	private static function confirmation(array $state, string $reservationId): ?array
	{
		if ($state['acceptedCount'] > 0)
		{
			return $state['confirmedReservationId'] === $reservationId ? ['result' => 1] : null;
		}
		if (($state['reservation']['id'] ?? null) !== $reservationId)
		{
			return null;
		}

		$state['acceptedCount'] = 1;
		$state['confirmedReservationId'] = $reservationId;
		$state['confirmedContextId'] = $state['reservation']['contextId'] ?? null;
		$state['confirmedCandidate'] = $state['reservation']['candidate'] ?? null;
		$state['reservation'] = null;

		return ['value' => $state, 'result' => 1];
	}
}
