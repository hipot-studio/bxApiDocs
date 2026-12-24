<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Vibeoffice\Clients\LegacyRecoveryClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Clients\RetainedRetirementClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Logging\DiagnosticContext;
use Bitrix\Disk\Document\Vibeoffice\Logging\LoggerProvider;
use Bitrix\Disk\Document\Vibeoffice\Models\PlatformSessionTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\SignatureStatus;
use Bitrix\Disk\File;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class StuckOriginalRecovery
{
	public const REOPEN_HOST_CODE = 'original_generation_retired';
	public const PENDING_HOST_CODE = 'original_retirement_pending';
	private const PLACEMENT_PROOF = 'retiringOriginalPlacement';

	public function __construct(private readonly DocumentStateRepository $repository = new DocumentStateRepository())
	{
	}

	/** @param callable(): Result $validateAccess */
	public function tryRecover(
		DocumentSession $session,
		RetainedRetirementClientInterface $client,
		float $deadline,
		callable $validateAccess,
		?Result $openFailure = null,
	): ?Result
	{
		$context = $session->getContext();
		if (!$session->isEdit() || $session->isVersion() || !$context || $context->getAttachedObjectId()
			|| $context->getExternalLinkId() || $session->getExternalLinkId() || !$client->isTrustedTransport()
			|| DocumentStateRepository::hasOpenTransaction() || DocumentStateRepository::holdsAnyLock()
			|| $deadline <= hrtime(true) / 1e9)
		{
			return null;
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$key = HostDocumentKey::resolve($session);
			$state = $this->repository->getByKey($key);
			$authority = $this->repository->retirementAuthority();
			if (!$state || !HostDocumentKey::matchesSharedEditScope($state, $key)
				|| (int)$state['OBJECT_ID'] !== (int)$session->getObjectId()
				|| SaveRecoveryReference::readCopyRecord($state) !== null)
			{
				return null;
			}

			$retired = (int)$state['EDIT_FENCE_STATE'] === 2;
			$historical = $retired ? null : $this->historicalPlacement($key);
			$refusal = ($openFailure?->getErrors()[0] ?? null)?->getCustomData();
			if (!$retired && ($refusal['responseVerified'] ?? null) === true
				&& ($refusal['httpStatus'] ?? null) === 410 && ($refusal['platformCode'] ?? null) === 'document_key_retired')
			{
				$carrier = $historical === null ? null : DocumentSession::loadById($historical['sessionId']);
				if (!$carrier || !isset(DocumentSessionManager::extractVoMetadata($carrier)[self::PLACEMENT_PROOF]))
				{
					// A different workflow retired the room. Preserve the regular saved-file recovery path.
					return null;
				}
			}
			if ($authority === null || (!$retired && $historical === null))
			{
				return $openFailure;
			}
			$check = function (array $locked, File $file) use ($session, $authority, $historical, $validateAccess): Result {
				$binding = SessionRegistry::findMatchingBinding($session);
				$access = $binding === null ? null : SharedSessionScope::access($binding);
				$checker = new SharedEditingAccess();
				$retired = (int)$locked['EDIT_FENCE_STATE'] === 2;
				if (!$retired && ((int)$locked['CONFLICTED'] !== 0
					|| (int)$locked['EXPECTED_FILE_ID'] !== (int)$file->getFileId()
					|| (int)$locked['EXPECTED_CONTENT_VERSION'] !== (int)$file->getGlobalContentVersion()
					|| (string)$locked['EXPECTED_ETAG'] !== (string)$file->getEtag()))
				{
					return (new Result())->addError(new Error('The editing source changed.', OpenFailureCode::SOURCE_CHANGED));
				}
				if ($file->isLink() || $this->repository->retirementAuthority() !== $authority
					|| !$access || $access['sourceType'] !== 'internal' || $access['actorUserId'] === null
					|| (int)$binding['ACCESS_REVOKE_STATE'] !== 0 || !$checker->isCurrentVisitor($access)
					|| !in_array($binding['STATUS'], [PlatformSessionTable::STATUS_PENDING,
						PlatformSessionTable::STATUS_ACTIVE], true))
				{
					return (new Result())->addError(new Error('The original editing binding is unavailable.', 'open_identity_mismatch'));
				}
				if (!$retired && ($historical === null || !$this->repository->matchesTerminalPlacement($locked, $historical)))
				{
					return (new Result())->addError(new Error('Unknown original platform.', 'open_authority_mismatch'));
				}
				$fresh = $checker->revalidate($file, $access);
				if (!$fresh->isSuccess() || ($fresh->getData()['contextHash'] ?? null) !== $access['contextHash'])
				{
					return (new Result())->addError(new Error('The editing access changed.', 'open_access_revoked'));
				}

				return $validateAccess();
			};
			$checked = $this->repository->checkRetainedSaveRetirement($state, $deadline, $check);
			if (!$checked->isSuccess())
			{
				return $checked;
			}
			if (!$checked->getData()['retired'])
			{
				$platform = $this->historicalPlatform($state, $historical, $authority, $client, $deadline, $check);
				$deliveryIds = $this->confirmRetirement($client, $key, $deadline, $platform);
				if (!is_array($deliveryIds))
				{
					if ($deliveryIds === null)
					{
						return (new Result())->addError(new Error(
							'Waiting for the retirement receipt.', OpenFailureCode::InProgress->value,
							['retryAfter' => 2, 'hostCode' => self::PENDING_HOST_CODE],
						));
					}

					return $openFailure;
				}
				$retired = $this->repository->retireAfterRetainedSave(
					$state, $checked->getData()['content'], $deadline, $check,
				);
				if (!$retired->isSuccess())
				{
					return $retired;
				}
				if ($retired->getData()['retired'])
				{
					LoggerProvider::get('disk.vibeoffice.state')->warning('vibeoffice state', [
						'operation' => 'original_recovery',
						'code' => 'original_retired',
						'delivery_ids' => $deliveryIds,
						'document_correlation_id' => DiagnosticContext::documentCorrelationId($key),
					]);
				}
			}

			return (new Result())->addError(new Error(
				'Reopen the current document.', OpenFailureCode::InProgress->value,
				['retryAfter' => 1, 'hostCode' => self::REOPEN_HOST_CODE],
			));
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/** The first shared reservation must identify the original room, even if later users also opened the key. */
	private function historicalPlacement(string $key): ?array
	{
		$row = PlatformSessionTable::query()->setSelect(['DOCUMENT_SESSION_ID', 'API_SESSION_ID', 'EDITOR_KEY', 'REV'])
			->where('HOST_DOC_KEY', $key)->whereNotNull('OPEN_TOKEN')->where('DOCUMENT_SESSION_ID', '>', 0)
			->setOrder(['ID' => 'ASC'])->setLimit(1)->fetch();
		$rev = (int)($row['REV'] ?? 0);
		$editorKey = $row['EDITOR_KEY'] ?? '';
		if (empty($row['API_SESSION_ID']) || $rev <= 0
			|| preg_match('/\A[A-Za-z0-9_-]{43}\.' . $rev . '\z/', $editorKey) !== 1)
		{
			return null;
		}

		return ['editorKey' => $editorKey, 'rev' => $rev, 'sessionId' => (int)$row['DOCUMENT_SESSION_ID']];
	}

	private function historicalPlatform(
		array $state,
		array $placement,
		array $authority,
		RetainedRetirementClientInterface $client,
		float $deadline,
		callable $check,
	): ?string
	{
		$key = $state['HOST_DOC_KEY'];
		$carrier = DocumentSession::loadById($placement['sessionId']);
		if (!$carrier || HostDocumentKey::resolve($carrier) !== $key || !$client instanceof LegacyRecoveryClientInterface)
		{
			return null;
		}
		$identity = $placement + [
			'hostDocKey' => $key, 'stateId' => (int)$state['ID'], 'generation' => $state['CONTENT_GENERATION'],
			'authority' => $authority['authority'],
		];
		$proof = DocumentSessionManager::extractVoMetadata($carrier)[self::PLACEMENT_PROOF] ?? null;
		if ($proof !== null)
		{
			$id = $proof['platformId'] ?? null;
			return SignatureStatus::isPlatformInstanceId($id) && $proof === $identity + ['platformId' => $id]
				&& ($authority['platformId'] === null || $id === $authority['platformId']) ? $id : null;
		}

		$saved = $client->getSavedStateWithClosedOutcome($key, $deadline);
		$data = $saved->getData();
		$id = $data['platformInstanceId'] ?? null;
		$closed = ($data['ready'] ?? false) || ($data['reopen_from_host'] ?? false) ? $data : ($data['recovery'] ?? []);
		if (!$saved->isSuccess() || !SignatureStatus::isPlatformInstanceId($id)
			|| ($authority['platformId'] !== null && $id !== $authority['platformId'])
			|| ($closed['editor_key'] ?? null) !== $placement['editorKey'] || ($closed['rev'] ?? null) !== $placement['rev'])
		{
			return null;
		}

		// Once retained, saved-state hides this room. Record the checked placement before sending the retirement.
		$proof = $identity + ['platformId' => $id];
		$pinned = $this->repository->checkRetainedSaveRetirement(
			$state, $deadline, function (array $locked, File $file) use ($check, $proof, $carrier): Result {
				$access = $check($locked, $file);
				if (!$access->isSuccess())
				{
					return $access;
				}
				$written = (new DocumentSessionManager())->mergeVoMetadataLocked($carrier, static function (array $vo) use ($proof): ?array {
					if (isset($vo[self::PLACEMENT_PROOF]) && $vo[self::PLACEMENT_PROOF] !== $proof)
					{
						return null;
					}
					$vo[self::PLACEMENT_PROOF] = $proof;
					return $vo;
				});

				return $written ? $access : (new Result())->addError(new Error('The original placement changed.', 'open_identity_mismatch'));
			},
		);

		return $pinned->isSuccess() ? $id : null;
	}

	/** @return list<int>|false|null Null means the request may have committed without a response. */
	private function confirmRetirement(
		RetainedRetirementClientInterface $client,
		string $key,
		float $deadline,
		?string $expectedPlatform,
	): array|false|null
	{
		if (!SignatureStatus::isPlatformInstanceId($expectedPlatform))
		{
			return false;
		}
		$answer = $client->retireRetained($key, $deadline);
		$received = $answer->getData()['platformInstanceId'] ?? null;
		if ($received !== null && $received !== $expectedPlatform)
		{
			return false;
		}
		if ($this->hasUnknownOutcome($answer))
		{
			return null;
		}
		$receipt = $answer->getData();
		$deliveryIds = $receipt['delivery_ids'] ?? null;

		return $answer->isSuccess() && $received === $expectedPlatform
			&& ($receipt['host_doc_key'] ?? null) === $key
			&& TerminalProof::validRetainedDeliveryIds($deliveryIds) ? $deliveryIds : false;
	}

	private function hasUnknownOutcome(Result $answer): bool
	{
		$errors = $answer->getErrors();
		if (count($errors) !== 1)
		{
			return false;
		}
		$error = $errors[0];
		$status = $error->getCustomData()['httpStatus'] ?? null;
		return in_array($error->getCode(), ['vibeoffice_transport_unknown', 'vibeoffice_open_deadline'], true)
			|| in_array($status, [502, 503, 504], true);
	}
}
