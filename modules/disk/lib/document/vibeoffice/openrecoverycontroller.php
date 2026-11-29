<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClientInterface;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

trait OpenRecoveryController
{
	private function isRecoverableOpenFailure(Result $result): bool
	{
		foreach ($result->getErrors() as $error)
		{
			$data = $error->getCustomData();
			if (in_array($error->getCode(), [
				SessionRegistry::ERROR_CODE_OPEN_UNRESOLVED,
				SessionRegistry::ERROR_CODE_OPEN_EXPIRED,
				SessionRegistry::ERROR_CODE_OPEN_SEALED,
			], true)
				|| (is_array($data) && ($data['responseVerified'] ?? false) === true
					&& in_array($data['platformCode'] ?? null,
						['open_operation_sealed', 'open_operation_recovery_required'], true)))
			{
				return true;
			}
		}
		return false;
	}

	private function isVerifiedOpenSeal(Result $result): bool
	{
		$data = $this->firstOpenError($result->getErrors())?->getCustomData();

		return is_array($data) && ($data['responseVerified'] ?? false) === true
			&& ($data['httpStatus'] ?? null) === 410
			&& ($data['platformCode'] ?? null) === SessionRegistry::ERROR_CODE_OPEN_SEALED;
	}

	private function isLocalOpenSealRefusal(Result $result): bool
	{
		return in_array($this->firstOpenError($result->getErrors())?->getCode(), [
			SessionRegistry::ERROR_CODE_OPEN_SEALED,
			SessionRegistry::ERROR_CODE_OPEN_ATTEMPT_MISSING,
		], true);
	}

	private function observeOpenRecoveryResult(Result $result): Result
	{
		if ($this->openObservationScope !== null)
		{
			$this->openObservationScope->openRecovery['recovery_stage'] ??= 'selection';
			$this->openObservationScope->openRecovery['recovery_reason'] = $result->isSuccess()
				? 'recovered' : $this->safeOpenErrorCode($result->getErrors());
		}

		return $result;
	}

	private function observeOpenRecoveryStage(string $stage): void
	{
		if ($this->openObservationScope !== null)
		{
			$this->openObservationScope->openRecovery['recovery_stage'] = $stage;
		}
	}

	private function recoverRegisteredOpen(
		DocumentSession $session,
		ProtocolClientInterface $client,
		array $body,
		SessionRegistry $registry,
		array $binding,
		?string $token,
		?int $shortLinkId,
		OpenRetryPolicy $policy,
		callable $clock,
		callable $sleeper,
	): Result
	{
		$this->observeOpenRecoveryStage('authorize');
		$validate = function (DocumentSession $fresh, ?int $originProtocol = null) use ($session, $body, $binding): Result {
			$check = $this->validateFreshOpenSession($session);
			if (!$check->isSuccess())
			{
				return $check;
			}
			if ($this->unifiedLinkAccessLevel !== null)
			{
				$this->unifiedLinkAccessLevel = $this->resolveConfigAccessLevel($fresh);
			}
			$currentBinding = (new OpenRecoveryBinding($this->getConfiguration()))->loadStored();
			$authority = $currentBinding->getData();
			// Only a new resolve requires the platform to advertise recovery capability.
			if (!$currentBinding->isSuccess() || $authority['platformId'] !== $binding['platformId']
				|| $authority['hostId'] !== $binding['hostId']
				|| $authority['connectionRevision'] !== $binding['connectionRevision']
				|| ($originProtocol === null && !$authority['available'])
				|| ($originProtocol === 0 && $authority['legacyConfirmedRevision'] !== $authority['connectionRevision']))
			{
				return (new Result())->addError(new Error('The open authority changed.', 'open_authority_mismatch'));
			}
			$link = $fresh->getContext()?->getExternalLink();
			$file = $fresh->getFile();
			$storage = $file?->getStorage();
			if (!$file || !$storage)
			{
				return (new Result())->addError(new Error('Vibeoffice access was revoked.', 'open_access_revoked'));
			}
			// The storage and its security context can outlive the network call in this request.
			$security = $storage->getProxyType()->getSecurityContextByUser($this->getCurrentUser()->getId());
			if ($security instanceof \Bitrix\Disk\Security\DiskSecurityContext)
			{
				$security->checkUnifiedLink($this->unifiedLinkAccessLevel !== null);
			}
			if (!$link instanceof \Bitrix\Disk\ExternalLink && $this->unifiedLinkAccessLevel === null
				&& !($fresh->isEdit() ? $fresh->canEdit($security) : $fresh->canRead($security)))
			{
				return (new Result())->addError(new Error('Vibeoffice access was revoked.', 'open_access_revoked'));
			}
			\Bitrix\Main\DI\ServiceLocator::getInstance()
				->get(\Bitrix\Disk\Internal\Access\DownloadAccess::class)
				->invalidateObjectOption((int)$file->getRealObjectId());
			$canDownload = $link instanceof \Bitrix\Disk\ExternalLink
				? $this->canDownloadByExternalLink($fresh, $link)
				: ($this->unifiedLinkAccessLevel?->canEdit() || $file->canDownload($security));
			$freshBody = $this->buildOpenBody($fresh, $fresh->getFile(), isset($body['document']['url']), $canDownload);
			$current = $this->recoveryConstraints($freshBody);
			$requested = $this->recoveryConstraints($body);
			$allowed = $current['mode'] === $requested['mode'];
			foreach (['download', 'print', 'chat'] as $permission)
			{
				$allowed = $allowed && (!$requested[$permission] || $current[$permission]);
			}
			if (!$allowed || ($freshBody['user']['id'] ?? null) !== ($body['user']['id'] ?? null))
			{
				return (new Result())->addError(new Error('The current open permissions changed.', 'open_identity_mismatch'));
			}
			return $currentBinding;
		};
		$fresh = DocumentSession::loadById((int)$session->getId());
		$check = $fresh ? $validate($fresh) : (new Result())->addError(new Error('Session missing.', 'open_identity_mismatch'));
		if (!$check->isSuccess())
		{
			return $check;
		}
		$binding = $check->getData();
		$participant = $this->resolveOpenParticipant($body, $shortLinkId);
		$manualRetry = \Bitrix\Main\Context::getCurrent()?->getRequest()->getQuery('openRecoveryRetry');
		$retryNonce = is_string($manualRetry) && $manualRetry !== '' ? $manualRetry : null;
		$this->observeOpenRecoveryStage('claim');
		$claimResult = $registry->claimOpenRecovery(
			$session, $binding, $body, $token, $participant, $shortLinkId, $retryNonce,
		);
		if (!$claimResult->isSuccess())
		{
			return $claimResult;
		}
		$claim = $claimResult->getData();
		if ($claim['pending'] ?? false)
		{
			return $this->openRecoveryWait($claim, 2);
		}
		$recovery = $claim['recovery'];
		$validateResolved = static fn(DocumentSession $fresh): Result => $validate($fresh, $recovery['originProtocol']);
		$request = [
			'host_open_id' => $claim['openToken'], 'recovery_id' => $recovery['recoveryId'],
			'origin_protocol' => $recovery['originProtocol'],
			'expected_platform_id' => $recovery['platformId'], 'expected_host_id' => $recovery['hostId'],
			'user' => ['id' => $recovery['userId']],
			'document' => ['filetype' => $recovery['filetype']],
			'current_constraints' => $this->recoveryConstraints($body),
		];
		if ($recovery['originProtocol'] === 1)
		{
			$request['document']['source_generation'] = $recovery['sourceGeneration'];
		}
		if (is_string($recovery['origin']))
		{
			$request['client']['origin'] = $recovery['origin'];
		}
		try
		{
			$this->observeOpenRecoveryStage('resolve');
			$response = $client->resolveOpenOperation(HostDocumentKey::resolve($session), $request);
			$this->recordUnsupportedOpenRecovery($response);
			if (!$response->isSuccess())
			{
				$released = $this->isUnsupportedOpenRecovery($response)
					? $registry->abandonUnsupportedOpenRecovery($claim) : $registry->releaseOpenRecovery($claim);

				return $released->isSuccess() ? $response : $released;
			}
			$this->observeOpenRecoveryStage('apply');
			$applied = $registry->completeOpenRecovery($claim, $response->getData(), $validateResolved);
			if (!$applied->isSuccess())
			{
				$registry->releaseOpenRecovery($claim);
				return $applied;
			}
		}
		catch (\Throwable)
		{
			$registry->releaseOpenRecovery($claim);
			return (new Result())->addError(new Error('Open recovery response was lost.', 'open_recovery_transport_unknown'));
		}
		$data = $applied->getData();
		if ($data['closed'] ?? false)
		{
			return (new Result())->addError(new Error('The recovered session was closed.', 'vibeoffice_session_closed'));
		}
		if ($data['resumed'] ?? false)
		{
			return (new Result())->setData(['editorConfig' => new EditorConfigResponse(
				$data['openConfig'], $session->getExternalHash(),
			)]);
		}
		if ($data['restarted'] ?? false)
		{
			$this->observeOpenRecoveryStage('open_successor');
			unset($body['host_open_id'], $body['operation_protocol'], $body['expected_platform_id'],
				$body['expected_host_id'], $body['document']['source_generation']);
			$opened = $this->openRegisteredDocumentSession(
				$session, $client, $body, $policy, $registry, $clock, $sleeper,
				validateFresh: true, recoverStale: false,
			);
			if (!$opened->isSuccess())
			{
				return $opened;
			}
			// Preserve the verified successor and its settled send before checking access again.
			$fresh = DocumentSession::loadById((int)$session->getId());
			$check = $fresh ? $validateResolved($fresh)
				: (new Result())->addError(new Error('Session missing.', 'open_identity_mismatch'));

			return $check->isSuccess() ? $opened : $check;
		}
		if ($data['pending'] ?? false)
		{
			if ($data['resolveCalls'] >= 6 || $data['remainingMs'] <= 0)
			{
				return $registry->claimOpenRecovery(
					$session, $binding, $body, $claim['openToken'], $claim['participant'], $shortLinkId, null,
				);
			}
			return $this->openRecoveryWait($data, $data['retryAfter']);
		}
		return (new Result())->addError(new Error('Open recovery requires attention.', $data['reasonCode']));
	}

	private function isUnsupportedOpenRecovery(Result $result): bool
	{
		foreach ($result->getErrors() as $error)
		{
			$data = $error->getCustomData();
			if (is_array($data) && ($data['responseVerified'] ?? false) === true
				&& ($data['httpStatus'] ?? null) === 409
				&& ($data['platformCode'] ?? null) === 'open_recovery_unsupported')
			{
				return true;
			}
		}

		return false;
	}

	private function recordUnsupportedOpenRecovery(Result $result): void
	{
		foreach ($result->getErrors() as $error)
		{
			$data = $error->getCustomData();
			if (is_array($data) && ($data['responseVerified'] ?? false) === true
				&& ($data['httpStatus'] ?? null) === 409
				&& ($data['platformCode'] ?? null) === 'open_recovery_unsupported')
			{
				(new OpenRecoveryBinding($this->getConfiguration()))->markUnavailable();
				return;
			}
		}
	}

	private function recoveryConstraints(array $body): array
	{
		$permissions = $body['document']['permissions'] ?? [];
		return ['mode' => $body['grant']['mode'],
			'download' => $permissions['download'] ?? true, 'print' => $permissions['print'] ?? true,
			'chat' => $permissions['chat'] ?? true];
	}

	private function openRecoveryWait(array $budget, int $retryAfter): Result
	{
		return (new Result())->addError(new Error('Open recovery is pending.', 'open_recovery_pending',
			['recoveryId' => $budget['recoveryId'], 'retryAfter' => $retryAfter,
				'remainingMs' => $budget['remainingMs'], 'resolveCalls' => $budget['resolveCalls']]));
	}
}
