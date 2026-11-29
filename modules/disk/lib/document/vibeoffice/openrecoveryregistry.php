<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Document\Vibeoffice\Models\PlatformSessionTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\DeliveryTable;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UuidGenerator;

trait OpenRecoveryRegistry
{
	public function recordLegacyTerminal(string $key, bool $pendingOnly = false, ?int $deliveryId = null): Result
	{
		return $this->stateRepository->withLockedDocument($key, function () use ($key, $pendingOnly, $deliveryId): Result {
			$registeredIds = $this->getSessionIds($key);
			$query = DocumentSessionTable::query()->setSelect(['*'])
				->where('SERVICE', DocumentService::Vibeoffice->value)
			;
			if (HostDocumentKey::isStable($key))
			{
				$rows = $registeredIds === [] ? [] : DocumentStateRepository::fetchAllForUpdate(
					$query->whereIn('ID', $registeredIds),
				);
			}
			else
			{
				$filter = Query::filter()->logic('or')->where('EXTERNAL_HASH', $key);
				if ($registeredIds !== [])
				{
					$filter->whereIn('ID', $registeredIds);
				}
				$rows = DocumentStateRepository::fetchAllForUpdate($query->where($filter));
			}
			$ids = [];
			foreach ($rows as $row)
			{
				$session = DocumentSession::buildFromArray($row);
				if (HostDocumentKey::resolve($session) !== $key)
				{
					continue;
				}
				$vo = DocumentSessionManager::extractVoMetadata($session);
				if ($pendingOnly && $deliveryId !== null
					&& isset($vo['legacyTerminalDeliveries'][(string)$deliveryId]))
				{
					continue;
				}
				$recoveries = $vo['openRecovery'] ?? [];
				$attempts = $vo['openAttempts'] ?? [];
				if (!is_array($recoveries) || !is_array($attempts))
				{
					return $this->unresolved('The legacy terminal recovery state is unreadable.');
				}
				$pending = DocumentStateRepository::fetchAllForUpdate(PlatformSessionTable::query()
					->setSelect(['ID', 'OPEN_TOKEN'])->where('HOST_DOC_KEY', $key)
					->where('DOCUMENT_SESSION_ID', $session->getId())->where('STATUS', PlatformSessionTable::STATUS_PENDING));
				$pending = array_column($pending, null, 'OPEN_TOKEN');
				if ($pendingOnly && $pending === [])
				{
					continue;
				}
				$ids[] = (int)$session->getId();
				foreach ($recoveries as $token => &$recovery)
				{
					if ((!$pendingOnly || isset($pending[$token])) && is_array($recovery)
						&& in_array($recovery['status'] ?? null, ['reserved', 'admitted', 'resolving', 'attention'], true))
					{
						$recovery['legacyTerminal'] = true;
					}
				}
				unset($recovery);
				foreach ($attempts as $token => &$state)
				{
					if (($pendingOnly && !isset($pending[$token]))
						|| !OpenAttemptState::isValid($state) || $state['finalized'])
					{
						continue;
					}
					$recovery = $recoveries[$token] ?? null;
					if ($state['outstanding'] === 0
						&& !in_array($recovery['status'] ?? null, ['resolving', 'attention'], true))
					{
						$vo['legacyTerminalTokens'][$token] = true;
						$this->rememberTokenSessionId((string)$token, (int)$session->getId());
						$state['stop'] = true;
						$state['finalized'] = true;
						$state['owner'] = null;
						if (is_array($recovery))
						{
							$recoveries[$token]['legacyTerminal'] = true;
							$recoveries[$token]['status'] = 'closed';
						}
						if (isset($pending[$token]))
						{
							$deleted = PlatformSessionTable::delete($pending[$token]['ID']);
							if (!$deleted->isSuccess())
							{
								return (new Result())->addErrors($deleted->getErrors());
							}
							unset($pending[$token]);
						}

						continue;
					}
					$vo['legacyTerminalTokens'][$token] = true;
					if (is_array($recovery)
						&& in_array($recovery['status'] ?? null, ['reserved', 'admitted', 'resolving', 'attention'], true))
					{
						$recoveries[$token]['legacyTerminal'] = true;
					}
					else
					{
						$state['stop'] = true;
					}
				}
				unset($state);
				foreach ($pending as $token => $pendingRow)
				{
					if ($token !== '' && !array_key_exists($token, $attempts))
					{
						$vo['legacyTerminalTokens'][$token] = true;
					}
				}
				if ($pendingOnly && $deliveryId !== null)
				{
					$vo['legacyTerminalDeliveries'][(string)$deliveryId] = true;
					$vo['legacyTerminalDeliveries'] = array_slice($vo['legacyTerminalDeliveries'], -32, null, true);
				}
				$vo['openAttempts'] = $attempts;
				$vo['openRecovery'] = $recoveries;
				if (!(new DocumentSessionManager())->persistOpenAttemptTransition($session,
					static fn(array $metadata): array => $vo))
				{
					return $this->unresolved('The legacy terminal recovery fact could not be saved.');
				}
			}
			if ($pendingOnly)
			{
				return (new Result())->setData(['sessionIds' => $ids]);
			}
			$registered = PlatformSessionTable::query()->setSelect(['API_SESSION_ID'])
				->where('HOST_DOC_KEY', $key)->whereNotNull('API_SESSION_ID')->fetchAll();
			$closed = $this->applyClosed($key, array_column($registered, 'API_SESSION_ID'), []);

			return $closed->isSuccess() ? (new Result())->setData([
				'sessionIds' => array_values(array_unique(array_merge($ids, $closed->getData()['sessionIds']))),
			]) : $closed;
		});
	}

	/** A verified 410 suppresses primary sends while resolve is still required to settle the attempt. */
	public function markOpenSealed(OpenSendRight $right): Result
	{
		if (!$right->consume())
		{
			return $this->unresolved('The sealed OPEN send was already settled.');
		}

		$token = $right->getOpenToken();
		$marked = $this->withOpenToken($token, function (array $row) use ($right, $token): Result {
			if ($row['HOST_DOC_KEY'] !== $right->getHostDocKey()
				|| (int)$row['DOCUMENT_SESSION_ID'] !== $right->getDocumentSessionId())
			{
				return $this->unresolved('The sealed OPEN belongs to another carrier.');
			}
			$session = $this->fetchLockedSession($right->getDocumentSessionId());
			if (!$session || HostDocumentKey::resolve($session) !== $row['HOST_DOC_KEY'])
			{
				return $this->unresolved('The sealed OPEN carrier is unavailable.');
			}
			$stateKnown = false;
			$saved = (new DocumentSessionManager())->persistOpenAttemptTransition(
				$session,
				function (array $vo) use ($token, &$stateKnown): array {
					$state = $this->readAttemptState($vo, $token);
					$stateKnown = is_array($state);
					if ($stateKnown && $state['finalized'])
					{
						return $vo;
					}
					if ($stateKnown)
					{
						$state['stop'] = true;
						$vo['openAttempts'][$token] = $state;
					}
					$vo[OpenAttemptState::SEALED_TOKENS_KEY][$token] = true;

					return $vo;
				},
			);

			return $saved ? (new Result())->setData(['attemptStateKnown' => $stateKnown])
				: $this->unresolved('The sealed OPEN could not be recorded.');
		});

		return $marked->isSuccess() ? $this->sealedOpenError($marked->getData()['attemptStateKnown']) : $marked;
	}

	private function sealedOpenRefusal(array $vo, string $token): ?Result
	{
		return ($vo[OpenAttemptState::SEALED_TOKENS_KEY][$token] ?? false) === true
			? $this->sealedOpenError(is_array($this->readAttemptState($vo, $token)))
			: null;
	}

	private function sealedOpenError(bool $stateKnown): Result
	{
		return $stateKnown
			? $this->failure('The previous OPEN must be resolved.', self::ERROR_CODE_OPEN_SEALED)
			: $this->failure('The sealed historical OPEN has no attempt state.', self::ERROR_CODE_OPEN_ATTEMPT_MISSING);
	}

	public function prepareOpenRecovery(string $token, array $binding, array $body): Result
	{
		return $this->withOpenToken($token, fn(array $row): Result =>
			$this->prepareLockedOpenRecovery($row, $token, $binding, $body));
	}

	private function prepareLockedOpenRecovery(array $row, string $token, array $binding, array $body): Result
	{
		$session = $this->fetchLockedSession((int)$row['DOCUMENT_SESSION_ID']);
		if (!$session || !$session->isActive())
		{
			return $this->unresolved('The open recovery carrier is unavailable.');
		}
		$vo = DocumentSessionManager::extractVoMetadata($session);
		$recovery = $vo['openRecovery'][$token] ?? null;
		$state = $this->readAttemptState($vo, $token);
		if ($recovery !== null && !$this->recoveryBindingMatches($recovery, $binding, $body, $row['HOST_DOC_KEY']))
		{
			return $this->unresolved('The original open identity changed.');
		}
		$unsent = is_array($state) && $state['fingerprint'] === null && $state['outstanding'] === 0;
		if ($unsent && is_array($recovery) && $recovery['originProtocol'] === 1
			&& ($recovery['status'] ?? null) === 'reserved')
		{
			$recovery = null;
		}
		if ($recovery === null)
		{
			if ($this->readAttemptState($vo, $token) === null
				&& OpenAttemptState::isLegacyRow($vo, (int)$row['ID'])
				&& $row['STATUS'] === PlatformSessionTable::STATUS_PENDING && $row['API_SESSION_ID'] === null)
			{
				return (new Result())->setData(['legacyReplay' => true]);
			}
			$recovery = $this->newRecoverySnapshot($session, $row, $binding, $body, $vo);
			if ($recovery === null || !$this->persistRecoverySnapshot($session, $token, $recovery))
			{
				return $this->unresolved('The original open source is unknown.');
			}
		}
		if (!$this->recoveryBindingMatches($recovery, $binding, $body, $row['HOST_DOC_KEY']))
		{
			return $this->unresolved('The original open identity changed.');
		}

		return (new Result())->setData(['recovery' => $recovery]);
	}

	/** Pins the source and admits its body under one document lock; the caller sends it after commit. */
	public function admitOpenSendWithRecovery(
		string $token,
		array $binding,
		array $body,
		callable $fingerprint,
		?array $replayBody = null,
		?callable $sourceless = null,
	): Result
	{
		return $this->withOpenToken($token, function (array $row) use (
			$token, $binding, $body, $fingerprint, $replayBody, $sourceless,
		): Result {
			$prepared = $this->prepareLockedOpenRecovery($row, $token, $binding, $body);
			if (!$prepared->isSuccess())
			{
				return $prepared;
			}
			$recovery = $prepared->getData()['recovery'] ?? null;
			if ($recovery !== null && $recovery['originProtocol'] === 1)
			{
				$session = $this->fetchLockedSession((int)$row['DOCUMENT_SESSION_ID']);
				if (!$session)
				{
					return $this->unresolved('The open recovery carrier is unavailable.');
				}
				if (!$session->isVersion())
				{
					$file = \Bitrix\Disk\Internals\FileTable::query()->setSelect(['FILE_ID', 'GLOBAL_CONTENT_VERSION'])
						->where('ID', $session->getObjectId())->fetch();
					if (!$file || $file['GLOBAL_CONTENT_VERSION'] === null
						|| (int)$file['FILE_ID'] !== ($recovery['expectedFileId'] ?? null)
						|| (int)$file['GLOBAL_CONTENT_VERSION'] !== ($recovery['contentVersion'] ?? null))
					{
						return $this->unresolved('The original open source changed.');
					}
				}
				$body['operation_protocol'] = 1;
				$body['expected_platform_id'] = $recovery['platformId'];
				$body['expected_host_id'] = $recovery['hostId'];
				$body['document']['source_generation'] = $recovery['sourceGeneration'];
			}
			$digest = $fingerprint($body, $recovery);
			if (!is_string($digest))
			{
				return $this->unresolved('Vibeoffice open request cannot be bound to its token unambiguously.');
			}
			$sourcelessBody = $sourceless === null ? null : $sourceless($body);
			$sourcelessDigest = $sourcelessBody === null ? null : $fingerprint($sourcelessBody, $recovery);
			if ($replayBody !== null)
			{
				$replayBody = $body;
				if (array_key_exists('url', $replayBody['document'] ?? []))
				{
					$replayBody['document']['url'] = null;
				}
			}
			$admitted = $this->admitOpenSend(
				$token,
				$digest,
				$replayBody,
				is_string($sourcelessDigest) ? $sourcelessDigest : null,
			);
			if ($admitted->isSuccess() && ($admitted->getData()['sourceVersionDropped'] ?? false) === true)
			{
				$body = $sourcelessBody;
			}

			return $admitted->isSuccess() ? $admitted->setData($admitted->getData() + ['body' => $body]) : $admitted;
		});
	}

	public function claimOpenRecovery(
		DocumentSession $session, array $binding, array $body,
		?string $token, ?string $participant = null, ?int $shortLinkId = null,
		?string $retryNonce = null,
	): Result
	{
		$key = HostDocumentKey::resolve($session);
		$result = $this->stateRepository->withLockedDocument($key, function () use (
			$session, $binding, $body, $token, $participant, $shortLinkId, $retryNonce, $key,
		): Result {
			$fresh = $this->fetchLockedSession((int)$session->getId());
			if (!$fresh || !$fresh->isActive() || HostDocumentKey::resolve($fresh) !== $key)
			{
				return $this->unresolved('The recovery carrier changed.');
			}
			$vo = DocumentSessionManager::extractVoMetadata($fresh);
			$latest = $this->resolveLatestAttempt($vo, $participant);
			$token ??= is_array($latest) ? ($latest['token'] ?? null) : null;
			if (!is_string($token) || $token === '' || ($latest['token'] ?? null) !== $token)
			{
				return $this->unresolved('The recovery attempt does not belong to this participant.');
			}
			$row = $this->fetchLocked(PlatformSessionTable::query()->setSelect(['*'])
				->where('OPEN_TOKEN', $token)->where('DOCUMENT_SESSION_ID', $fresh->getId()));
			if (!$row || $row['HOST_DOC_KEY'] !== $key)
			{
				return $this->unresolved('The recovery reservation is unavailable.');
			}
			$rowShortLinkId = isset($row['SHORT_LINK_ID']) ? (int)$row['SHORT_LINK_ID'] : null;
			if ($rowShortLinkId !== $shortLinkId)
			{
				return $this->unresolved('The recovery attempt source does not match.');
			}
			$blocked = $this->unsupportedRecoveryFailure($vo, $token);
			if ($blocked !== null)
			{
				return $blocked;
			}
			$prepared = $this->prepareOpenRecovery($token, $binding, $body);
			if (!$prepared->isSuccess())
			{
				return $prepared;
			}
			$recovery = $prepared->getData()['recovery'] ?? null;
			if ($recovery === null)
			{
				return $this->sealedOpenRefusal($vo, $token)
					?? $this->unresolved('A stateless historical open cannot be recovered automatically.');
			}
			if ($recovery['originProtocol'] === 0
				&& ($binding['legacyConfirmedRevision'] ?? 0) !== $recovery['connectionRevision'])
			{
				return $this->failure('The historical open binding requires confirmation.', 'connection_binding_pending');
			}
			$now = time();
			$nonceAccepted = $this->normalizeUuid($retryNonce)
				&& ($recovery['retryNonce'] ?? null) === $retryNonce
				&& ($recovery['leaseUntil'] ?? 0) <= $now;
			if ($nonceAccepted)
			{
				$recovery['retryNonce'] = null;
				$recovery['budgetStartedAt'] = $now;
				$recovery['resolveCalls'] = 0;
			}
			$recovery['budgetStartedAt'] ??= $now;
			if ($now - $recovery['budgetStartedAt'] >= 30 || $recovery['resolveCalls'] >= 6)
			{
				$recovery['retryNonce'] ??= UuidGenerator::generateV4();
				if (!$this->persistRecoverySnapshot($fresh, $token, $recovery))
				{
					return $this->unresolved('The recovery retry could not be saved.');
				}
				return (new Result())->setData(['budgetExhausted' => true,
					'recoveryId' => $recovery['recoveryId'], 'retryNonce' => $recovery['retryNonce']]);
			}
			if (($recovery['leaseUntil'] ?? 0) > $now)
			{
				return (new Result())->setData(['pending' => true] + $this->recoveryWaitData($recovery));
			}
			$recovery['status'] = 'resolving';
			$recovery['recoveryId'] ??= UuidGenerator::generateV4();
			$recovery['leaseOwner'] = UuidGenerator::generateV4();
			$recovery['leaseGeneration']++;
			$recovery['leaseUntil'] = $now + 15;
			$recovery['resolveCalls']++;
			$recovery['updatedAt'] = $now;
			$saved = (new DocumentSessionManager())->persistOpenAttemptTransition($fresh,
				static function (array $vo) use ($token, $recovery): ?array {
					$state = $vo['openAttempts'][$token] ?? null;
					if (!OpenAttemptState::isValid($state))
					{
						return null;
					}
					$state['stop'] = true;
					$vo['openAttempts'][$token] = $state;
					$vo['openRecovery'][$token] = $recovery;
					return $vo;
				});
			return $saved ? (new Result())->setData([
				'openToken' => $token, 'recovery' => $recovery, 'participant' => $participant,
			]) : $this->unresolved('The recovery lease could not be saved.');
		});
		if ($result->isSuccess() && ($result->getData()['budgetExhausted'] ?? false))
		{
			return (new Result())->addError(new \Bitrix\Main\Error(
				'The open recovery waiting budget is exhausted.', 'open_recovery_budget_exhausted', $result->getData(),
			));
		}
		return $result;
	}

	public function resetOpenRecoveryBudget(DocumentSession $session, string $nonce, ?string $participant): Result
	{
		return $this->stateRepository->withLockedDocument(HostDocumentKey::resolve($session), function () use (
			$session, $nonce, $participant,
		): Result {
			$fresh = $this->fetchLockedSession((int)$session->getId());
			$vo = $fresh ? DocumentSessionManager::extractVoMetadata($fresh) : [];
			$latest = $this->resolveLatestAttempt($vo, $participant);
			$token = is_array($latest) ? ($latest['token'] ?? null) : null;
			$recovery = $token !== null ? ($vo['openRecovery'][$token] ?? null) : null;
			if (!$fresh || !$fresh->isActive() || !$this->normalizeUuid($nonce)
				|| !is_array($recovery) || ($recovery['retryNonce'] ?? null) !== $nonce
				|| ($recovery['leaseUntil'] ?? 0) > time())
			{
				return $this->unresolved('The manual recovery retry is no longer available.');
			}
			$recovery['retryNonce'] = null;
			$recovery['budgetStartedAt'] = time();
			$recovery['resolveCalls'] = 0;
			return $this->persistRecoverySnapshot($fresh, $token, $recovery)
				? new Result() : $this->unresolved('The manual recovery retry could not be saved.');
		});
	}

	public function releaseOpenRecovery(array $claim): Result
	{
		return $this->withOpenToken($claim['openToken'], function (array $row) use ($claim): Result {
			$session = $this->fetchLockedSession((int)$row['DOCUMENT_SESSION_ID']);
			$vo = $session ? DocumentSessionManager::extractVoMetadata($session) : [];
			$recovery = $vo['openRecovery'][$claim['openToken']] ?? null;
			if (!$session || !$this->ownsRecoveryLease($recovery, $claim['recovery']))
			{
				return $this->unresolved('The recovery owner changed.');
			}
			$recovery['leaseUntil'] = 0;
			return $this->persistRecoverySnapshot($session, $claim['openToken'], $recovery)
				? new Result() : $this->unresolved('The recovery lease could not be released.');
		});
	}

	private function unsupportedRecoveryFailure(array $vo, ?string $token): ?Result
	{
		$recovery = $token === null ? null : ($vo['openRecovery'][$token] ?? null);
		if (is_array($recovery) && ($recovery['status'] ?? null) === 'attention'
			&& ($recovery['reasonCode'] ?? null) === 'open_recovery_unsupported')
		{
			return $this->failure('The platform cannot resolve this open attempt.', 'open_recovery_unsupported');
		}

		return null;
	}

	public function abandonUnsupportedOpenRecovery(array $claim): Result
	{
		$token = (string)$claim['openToken'];

		return $this->withOpenToken($token, function (array $row) use ($claim, $token): Result {
			$session = $this->fetchLockedSession((int)$row['DOCUMENT_SESSION_ID']);
			$vo = $session ? DocumentSessionManager::extractVoMetadata($session) : [];
			$recovery = $vo['openRecovery'][$token] ?? null;
			if (!$session || !$this->ownsRecoveryLease($recovery, $claim['recovery']))
			{
				return $this->unresolved('The recovery owner changed.');
			}
			$state = $vo['openAttempts'][$token] ?? null;
			$canDiscard = OpenAttemptState::isValid($state)
				&& $state['outstanding'] === 0
				&& $state['stop']
				&& !$state['finalized']
				&& $state['candidate'] === 'none'
				&& $state['owner'] === null
				&& !$state['consumed']
				&& empty($vo[OpenAttemptState::SEALED_TOKENS_KEY][$token])
				&& empty($vo['legacyTerminalTokens'][$token])
				&& empty($recovery['legacyTerminal'])
				&& $row['STATUS'] === PlatformSessionTable::STATUS_PENDING
				&& $row['API_SESSION_ID'] === null;
			if (!$canDiscard)
			{
				$recovery['status'] = 'attention';
				$recovery['reasonCode'] = 'open_recovery_unsupported';
				$recovery['leaseUntil'] = 0;
				$recovery['updatedAt'] = time();

				return $this->persistRecoverySnapshot($session, $token, $recovery)
					? new Result() : $this->unresolved('The unsupported open recovery could not be saved.');
			}

			$deleted = PlatformSessionTable::delete($row['ID']);
			if (!$deleted->isSuccess())
			{
				return (new Result())->addErrors($deleted->getErrors());
			}
			$state['finalized'] = true;
			$vo['openAttempts'][$token] = $state;
			$this->discardUnsupportedOpenAttempt($vo, $token);

			return (new DocumentSessionManager())->persistOpenAttemptTransition($session,
				static fn(array $metadata): array => $vo)
				? new Result() : $this->unresolved('The unsupported open recovery could not be removed.');
		});
	}

	public function completeOpenRecovery(array $claim, array $response, callable $validateFresh): Result
	{
		$token = $claim['openToken'];
		return $this->withOpenToken($token, function (array $row) use ($token, $claim, $response, $validateFresh): Result {
			$session = $this->fetchLockedSession((int)$row['DOCUMENT_SESSION_ID']);
			$vo = $session ? DocumentSessionManager::extractVoMetadata($session) : [];
			$recovery = $vo['openRecovery'][$token] ?? null;
			if (!$session || !$session->isActive() || !$this->ownsRecoveryLease($recovery, $claim['recovery']))
			{
				return $this->unresolved('The recovery owner changed.');
			}
			$validation = $validateFresh($session);
			if (!$validation->isSuccess())
			{
				return $validation;
			}
			foreach (['platform_id' => 'platformId', 'host_id' => 'hostId', 'recovery_id' => 'recoveryId'] as $field => $key)
			{
				if (($response[$field] ?? null) !== $recovery[$key])
				{
					return $this->failure('The recovery response identity does not match.', 'open_authority_mismatch');
				}
			}
			if (($response['host_open_id'] ?? null) !== $token || !is_bool($response['sealed'] ?? null)
				|| !in_array($response['result'] ?? null, ['resume', 'restart_allowed', 'pending', 'needs_attention'], true)
				|| !in_array($response['session_state'] ?? null, ['none', 'terminal', 'live', 'unknown', 'save_refused'], true)
				|| !is_string($response['reason_code'] ?? null)
				|| ($response['sealed'] && !$this->normalizeUuid($response['resolution_id'] ?? null)))
			{
				return $this->unresolved('The recovery response is incomplete.');
			}
			if ($response['sealed'] && $recovery['resolutionId'] !== null
				&& $response['resolution_id'] !== $recovery['resolutionId'])
			{
				return $this->unresolved('The sealed operation resolution changed.');
			}
			$recovery['leaseUntil'] = 0;
			$recovery['updatedAt'] = time();
			$recovery['reasonCode'] = $response['reason_code'];
			if ($response['sealed'])
			{
				$recovery['resolutionId'] = $response['resolution_id'];
			}
			$result = $response['result'];
			$outcome = $response['session_state'];
			$legacyTerminal = ($recovery['legacyTerminal'] ?? false) === true
				|| ($vo['legacyTerminalTokens'][$token] ?? false) === true;
			if (in_array($result, ['resume', 'restart_allowed'], true)
				&& (!$response['sealed'] || ($result === 'resume' && $outcome !== 'live')
					|| ($result === 'restart_allowed' && !in_array($outcome, ['none', 'terminal', 'live'], true))))
			{
				return $this->unresolved('The recovery result contradicts its session outcome.');
			}
			if ($recovery['originProtocol'] === 0 && $result === 'restart_allowed'
				&& $this->hasUnknownRecoverySave($session, $recovery))
			{
				$result = 'needs_attention';
				$response['reason_code'] = 'saved_state_unknown';
				$recovery['reasonCode'] = 'saved_state_unknown';
			}
			$triple = $response['session'] ?? null;
			if (in_array($outcome, ['live', 'terminal'], true) || $triple !== null)
			{
				if (!is_array($triple) || !$this->normalizeUuid($triple['session_id'] ?? null)
					|| !$this->isEditorKey($triple['editor_key'] ?? null) || !$this->isRevision($triple['rev'] ?? null))
				{
					return $this->unresolved('The historical session identity is missing.');
				}
				$complete = $this->completeRecoveredOpen($token, $triple);
				if (!$complete->isSuccess() || ($complete->getData()['terminal'] && $result === 'resume' && !$legacyTerminal))
				{
					return $complete->isSuccess() ? $this->unresolved('The recovered session is already closed.') : $complete;
				}
				if ($outcome === 'terminal' || $legacyTerminal)
				{
					$outcome = 'terminal';
					$registered = $this->findUuid($triple['session_id']);
					$updated = PlatformSessionTable::update($registered['ID'], ['STATUS' => PlatformSessionTable::STATUS_TERMINATED,
						'UPDATE_TIME' => new DateTime()]);
					if (!$updated->isSuccess())
					{
						return (new Result())->addErrors($updated->getErrors());
					}
				}
				$recovery['apiSessionId'] = $triple['session_id'];
				$recovery['editorKey'] = $triple['editor_key'];
				$recovery['rev'] = $triple['rev'];
			}
			elseif (in_array($result, ['resume', 'restart_allowed'], true)
				&& ($row['STATUS'] !== PlatformSessionTable::STATUS_PENDING || $row['API_SESSION_ID'] !== null))
			{
				return $this->unresolved('An absent session conflicts with the local registry.');
			}
			$recovery['sessionOutcome'] = $outcome;
			if ($result === 'pending' || $result === 'needs_attention')
			{
				$recovery['status'] = $result === 'needs_attention' ? 'attention' : 'resolving';
				$saved = (new DocumentSessionManager())->persistOpenAttemptTransition($session,
					static function (array $vo) use ($token, $recovery, $response): ?array {
						$state = $vo['openAttempts'][$token] ?? null;
						if (!OpenAttemptState::isValid($state))
						{
							return null;
						}
						if ($response['sealed'])
						{
							$state['outstanding'] = 0;
							$state['stop'] = true;
							$state['finalized'] = true;
							$state['owner'] = null;
						}
						$vo['openAttempts'][$token] = $state;
						$vo['openRecovery'][$token] = $recovery;
						return $vo;
					});
				if (!$saved)
				{
					return $this->unresolved('The recovery result could not be saved.');
				}
				return (new Result())->setData(['pending' => $result === 'pending',
					'attention' => $result === 'needs_attention', 'reasonCode' => $response['reason_code'],
					'retryAfter' => max(2, min(5, (int)($response['retry_after_seconds'] ?? 2))),
				] + $this->recoveryWaitData($recovery));
			}
			$closed = $legacyTerminal && $result === 'resume';
			$recovery['status'] = $closed ? 'closed' : ($result === 'resume' ? 'resumed' : 'restarted');
			$paid = (new DocumentSessionManager())->persistOpenAttemptTransition($session,
				static function (array $vo) use ($token, $recovery, $result): ?array {
					$state = $vo['openAttempts'][$token] ?? null;
					if (!OpenAttemptState::isValid($state))
					{
						return null;
					}
					$state['outstanding'] = 0;
					$state['stop'] = true;
					$state['finalized'] = true;
					$state['consumed'] = false;
					$state['owner'] = null;
				unset($vo[OpenAttemptState::SEALED_TOKENS_KEY][$token]);
				if (($vo[OpenAttemptState::SEALED_TOKENS_KEY] ?? null) === [])
				{
					unset($vo[OpenAttemptState::SEALED_TOKENS_KEY]);
				}
					$vo['openAttempts'][$token] = $state;
					$vo['openRecovery'][$token] = $recovery;
					return $vo;
				});
			if (!$paid)
			{
				return $this->unresolved('The sealed open debt could not be saved.');
			}
			if ($closed)
			{
				$carrier = $this->fetchLockedSession((int)$session->getId());
				if (!$carrier)
				{
					return $this->unresolved('The open recovery carrier is unavailable.');
				}
				if (!$this->hasLiveSessions((int)$carrier->getId())
					&& !OpenAttemptState::hasUnfinishedRecovery(DocumentSessionManager::extractVoMetadata($carrier)))
				{
					$deactivated = DocumentSessionTable::update((int)$carrier->getId(),
						['STATUS' => DocumentSession::STATUS_NON_ACTIVE]);
					if (!$deactivated->isSuccess())
					{
						return $deactivated;
					}
				}

				return (new Result())->setData(['closed' => true]);
			}
			if ($result === 'resume')
			{
				$config = $response['open_config'] ?? null;
				if (!is_array($config) || ($config['session_id'] ?? null) !== $triple['session_id']
					|| ($config['editor_key'] ?? null) !== $triple['editor_key'] || ($config['rev'] ?? null) !== $triple['rev'])
				{
					return $this->unresolved('The recovered configuration has another session identity.');
				}
				return (new Result())->setData(['resumed' => true, 'openConfig' => $config]);
			}
			$rowShortLinkId = isset($row['SHORT_LINK_ID']) ? (int)$row['SHORT_LINK_ID'] : null;
			if ($outcome === 'none')
			{
				$delete = PlatformSessionTable::delete($row['ID']);
				if (!$delete->isSuccess())
				{
					return (new Result())->addErrors($delete->getErrors());
				}
			}
			$session = $this->fetchLockedSession((int)$session->getId());
			$vo = DocumentSessionManager::extractVoMetadata($session);
			$next = $this->reserveNewOpen($session, $row['HOST_DOC_KEY'], $vo, $token, $claim['participant'], $rowShortLinkId);
			if (!$next->isSuccess())
			{
				return $next;
			}
			$recovery['nextOpenToken'] = $next->getData()['openToken'];
			if (!$this->persistRecoverySnapshot($session, $token, $recovery))
			{
				return $this->unresolved('The recovery successor could not be saved.');
			}
			return (new Result())->setData(['restarted' => true, 'openToken' => $recovery['nextOpenToken']]);
		});
	}

	private function newRecoverySnapshot(DocumentSession $session, array $row, array $binding, array $body, array $vo): ?array
	{
		$state = $vo['openAttempts'][$row['OPEN_TOKEN']] ?? null;
		$document = $this->stateRepository->getByKey($row['HOST_DOC_KEY']);
		if (!OpenAttemptState::isValid($state) || !$document || !is_string($body['user']['id'] ?? null))
		{
			return null;
		}
		$protocol = $state['fingerprint'] === null && $state['outstanding'] === 0 ? 1 : 0;
		$snapshot = [
			'expectedFileId' => $vo['contentFileId'] ?? (int)$document['EXPECTED_FILE_ID'],
			'contentVersion' => $vo['contentVersion'] ?? null, 'savedVersionId' => $vo['savedVersionId'] ?? null,
			'contentGeneration' => $document['CONTENT_GENERATION'], 'hostDocKey' => $row['HOST_DOC_KEY'],
		];
		if ($protocol === 1 && !$session->isVersion())
		{
			$file = \Bitrix\Disk\Internals\FileTable::query()->setSelect(['FILE_ID', 'GLOBAL_CONTENT_VERSION'])
				->where('ID', $session->getObjectId())->fetch();
			if (!$file || $file['GLOBAL_CONTENT_VERSION'] === null || (int)$file['FILE_ID'] <= 0)
			{
				return null;
			}
			$snapshot['expectedFileId'] = (int)$file['FILE_ID'];
			$snapshot['contentVersion'] = (int)$file['GLOBAL_CONTENT_VERSION'];
			$snapshot['savedVersionId'] = DocumentSessionManager::getLatestSavedVersionId((int)$session->getObjectId());
		}
		return $snapshot + [
			'legacyTerminal' => ($vo['legacyTerminalTokens'][$row['OPEN_TOKEN']] ?? false) === true,
			'version' => 1, 'platformId' => $binding['platformId'], 'hostId' => $binding['hostId'],
			'connectionRevision' => $binding['connectionRevision'], 'originProtocol' => $protocol,
			'sourceGeneration' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)),
			'userId' => $body['user']['id'], 'filetype' => strtolower((string)($body['document']['filetype']
				?? $session->getFile()?->getExtension())),
			'origin' => $vo['clientOrigins'][$row['OPEN_TOKEN']] ?? null,
			'status' => 'reserved', 'recoveryId' => null, 'resolutionId' => null,
			'leaseOwner' => null, 'leaseGeneration' => 0, 'leaseUntil' => 0,
			'nextOpenToken' => null, 'budgetStartedAt' => null, 'resolveCalls' => 0, 'updatedAt' => time(),
		];
	}

	private function recoveryBindingMatches(mixed $recovery, array $binding, array $body, string $key): bool
	{
		return is_array($recovery) && ($recovery['version'] ?? null) === 1
			&& ($recovery['platformId'] ?? null) === $binding['platformId']
			&& ($recovery['hostId'] ?? null) === $binding['hostId']
			&& ($recovery['connectionRevision'] ?? null) === $binding['connectionRevision']
			&& ($recovery['userId'] ?? null) === ($body['user']['id'] ?? null)
			&& ($recovery['hostDocKey'] ?? null) === $key;
	}

	private function ownsRecoveryLease(mixed $current, array $claim): bool
	{
		return is_array($current) && ($current['status'] ?? null) === 'resolving'
			&& ($current['leaseOwner'] ?? null) === $claim['leaseOwner']
			&& ($current['leaseGeneration'] ?? null) === $claim['leaseGeneration'];
	}

	private function recoveryWaitData(array $recovery): array
	{
		return ['recoveryId' => $recovery['recoveryId'], 'resolveCalls' => $recovery['resolveCalls'],
			'remainingMs' => max(0, 30000 - max(0, time() - ($recovery['budgetStartedAt'] ?? time())) * 1000)];
	}

	private function persistRecoverySnapshot(DocumentSession $session, string $token, array $recovery): bool
	{
		return (new DocumentSessionManager())->persistOpenAttemptTransition($session,
			function (array $vo) use ($session, $token, $recovery): ?array {
				$vo['openRecovery'][$token] = $recovery;
				if (strlen(json_encode($vo, JSON_THROW_ON_ERROR)) > self::MAX_OPEN_CONTEXT_BYTES)
				{
					$rows = $this->findAttemptRows(array_keys($vo['openAttempts'] ?? []), $session->isView());
					$evictable = $session->isView() ? array_keys($vo['openAttempts'] ?? []) : array_keys($rows);
					$evicted = [];
					$protected = array_filter([$token, $recovery['nextOpenToken'] ?? null], 'is_string');
					$vo = $this->boundAttempts($vo, array_diff($evictable, $protected), $evicted, $session->isView());
					if ($vo === null)
					{
						return null;
					}
					foreach ($evicted as $oldToken)
					{
						if (($rows[$oldToken]['STATUS'] ?? null) === PlatformSessionTable::STATUS_PENDING
							&& !PlatformSessionTable::delete($rows[$oldToken]['ID'])->isSuccess())
						{
							return null;
						}
					}
				}
				return $vo;
			});
	}

	private function hasUnknownRecoverySave(DocumentSession $session, array $recovery): bool
	{
		if (!$session->isEdit())
		{
			return false;
		}
		if (!is_int($recovery['contentVersion']) || !is_int($recovery['savedVersionId']))
		{
			return true;
		}
		$delivery = DeliveryTable::query()->setSelect(['ID'])
			->where('HOST_DOC_KEY', HostDocumentKey::resolve($session))->where('EVENT', 'document.saved')
			->where('STATUS', '!=', DeliveryTable::STATUS_DONE)->setLimit(1)->fetch();
		if ($delivery !== false)
		{
			return true;
		}
		$current = \Bitrix\Disk\Internals\FileTable::query()->setSelect(['FILE_ID', 'GLOBAL_CONTENT_VERSION'])
			->where('ID', $session->getObjectId())->fetch();
		if (!$current)
		{
			return true;
		}
		if ((int)$current['GLOBAL_CONTENT_VERSION'] === $recovery['contentVersion']
			&& (int)$current['FILE_ID'] === $recovery['expectedFileId'])
		{
			return false;
		}
		$receipt = DeliveryTable::query()->setSelect(['ID'])
			->where('HOST_DOC_KEY', HostDocumentKey::resolve($session))->where('EVENT', 'document.saved')
			->where('STATUS', DeliveryTable::STATUS_DONE)->where('OUTCOME', DeliveryTable::OUTCOME_APPLIED)
			->where('RESULT_OBJECT_ID', $session->getObjectId())
			->where('RESULT_CONTENT_VERSION', (int)$current['GLOBAL_CONTENT_VERSION'])->setLimit(1)->fetch();
		return $receipt === false;
	}
}
