<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Models\DocumentSessionContext;
use Bitrix\Disk\Document\Vibeoffice\Clients\LegacyRecoveryClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClientFactory;
use Bitrix\Disk\Document\Vibeoffice\Clients\RetainedRetirementClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Clients\SaveRecoveryClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Logging\DiagnosticContext;
use Bitrix\Disk\Document\Vibeoffice\Logging\LoggerProvider;
use Bitrix\Disk\Document\Vibeoffice\Webhook\SignatureStatus;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Service\UnifiedLink\ShortLinkOpening;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Main\Web\Json;

final class HistoricalEditConfirmation
{
	public const ERROR_CONFIRMATION_REQUIRED = 'vibeoffice_historical_confirmation_required';
	public const TOKEN_FIELD = 'closedOutcomeToken';
	private const TOKEN_SALT = 'disk_vibeoffice_historical_confirmation_v2';
	private const TOKEN_MAX_LENGTH = 65536;
	private const TOKEN_LIFETIME_SECONDS = 900;
	private const RETIREMENT_WRITE_RESERVE_MS = 1200;

	public function __construct(private readonly DocumentStateRepository $repository = new DocumentStateRepository())
	{
	}

	/** @param array<string, bool> $candidates Keys and whether their saved state can be read. */
	public function offer(
		File $file,
		array $candidates,
		array $census,
		RetainedRetirementClientInterface $client,
		OpeningBudget $budget,
		?array $access,
	): ?Result
	{
		$objectId = (int)$file->getRealObjectId();
		$authority = $this->repository->retirementAuthority()['authority'] ?? null;
		if ($file->isDeleted() || $candidates === [] || $budget->remainingMs() <= 0 || $authority === null)
		{
			return null;
		}
		$editingAccess = new SharedEditingAccess();
		if ($access === null)
		{
			$verified = $editingAccess->verify(new DocumentSessionContext($objectId));
			if (!$verified->isSuccess())
			{
				return null;
			}
			$access = $verified->getData();
		}
		// Expiry is checked by re-reading the link when revalidating the signed source.
		unset($access['expiresAt']);
		if (!$editingAccess->revalidate($file, $access)->isSuccess())
		{
			return null;
		}

		$placements = [];
		foreach ($candidates as $key => $readSavedState)
		{
			if ($budget->remainingMs() <= 0 || !array_key_exists($key, $census['states'])
				|| SharedSessionScope::version($census['states'][$key]) !== 0
				|| ($census['states'][$key] === null && $this->repository->getByKey($key) !== null))
			{
				return null;
			}
			$placement = $readSavedState && $client instanceof LegacyRecoveryClientInterface && $budget->remainingMs() > 0
				? self::placementFingerprint($client->getSavedStateWithClosedOutcome($key, $budget->deadlineForOpen()))
				: null;
			if ($placement === null && $readSavedState && $client instanceof SaveRecoveryClientInterface)
			{
				$recovery = $client->getSaveRecovery($key, $budget->deadlineForOpen());
				if (!$recovery->isSuccess() || ($recovery->getData()['state'] ?? null) === 'pending')
				{
					return null;
				}
			}
			$placements[hash('sha256', $key)] = $placement;
		}
		if ($budget->remainingMs() <= 0)
		{
			return null;
		}
		$token = self::signToken([
			'objectId' => $objectId,
			'userId' => (int)CurrentUser::get()->getId(),
			'file' => self::fileFingerprint($file),
			'census' => self::censusFingerprint($census),
			'placements' => $placements,
			'access' => $access,
			'authority' => $authority,
			'expiresAt' => time() + self::TOKEN_LIFETIME_SECONDS,
		]);
		if (strlen($token) > self::TOKEN_MAX_LENGTH)
		{
			return null;
		}

		return (new Result())->addError(new Error(
			'Continuing from the host version requires confirmation.',
			self::ERROR_CONFIRMATION_REQUIRED,
			['token' => $token],
		));
	}

	public function confirm(string $token, OpeningBudget $budget, ?ShortLinkOpening $shortLink = null): Result
	{
		$scope = self::readToken($token);
		if ($scope === null || !self::matchesShortLink($scope, $shortLink))
		{
			return self::unavailable('confirmation_scope');
		}
		$key = null;
		if ($budget->remainingMs() <= 0 || DocumentStateRepository::hasOpenTransaction()
			|| DocumentStateRepository::holdsAnyLock())
		{
			return self::unavailable('budget_expired', $key, busy: true);
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$validate = function (File $file, array $census) use ($scope): bool {
				return !$file->isDeleted() && $scope['expiresAt'] > time()
					&& self::fileFingerprint($file) === $scope['file']
					&& self::censusFingerprint($census) === $scope['census']
					&& ($this->repository->retirementAuthority()['authority'] ?? null) === $scope['authority']
					&& (new SharedEditingAccess())->revalidate($file, $scope['access'])->isSuccess();
			};
			$census = $this->repository->getOldEditCensus($scope['objectId'], $budget);
			$keys = [];
			foreach ($census['states'] as $censusKey => $state)
			{
				$censusKey = (string)$censusKey;
				$hash = hash('sha256', $censusKey);
				if (array_key_exists($hash, $scope['placements']))
				{
					if ($state === null && $this->repository->getByKey($censusKey) !== null)
					{
						return self::unavailable('confirmation_scope', $censusKey);
					}
					$keys[$censusKey] = $scope['placements'][$hash];
				}
			}
			$key = array_key_first($keys);
			$file = File::loadById($scope['objectId']);
			if (count($keys) !== count($scope['placements']) || $file === null || !$validate($file, $census))
			{
				return self::unavailable('confirmation_scope', $key);
			}
			$client = ProtocolClientFactory::create();
			if (!($client instanceof RetainedRetirementClientInterface) || !$client->isTrustedTransport())
			{
				return self::unavailable('untrusted_transport', $key);
			}
			foreach ($keys as $key => $placement)
			{
				if ($placement === null)
				{
					continue;
				}
				if ($budget->remainingMs() <= 0)
				{
					return self::unavailable('budget_expired', $key, busy: true);
				}
				$response = $client instanceof LegacyRecoveryClientInterface
					? $client->getSavedStateWithClosedOutcome($key, $budget->deadlineForOpen())
					: null;
				if (self::placementFingerprint($response) === $placement || self::wasRetired($client, $key, $budget))
				{
					continue;
				}
				$code = ($response?->getErrors()[0] ?? null)?->getCode();
				if (in_array($code, ['vibeoffice_transport_unknown', 'vibeoffice_open_deadline', 408, 502, 503, 504], true))
				{
					return self::unavailable('saved_state_failed', $key, $response, busy: true);
				}

				return self::unavailable('placement_mismatch', $key);
			}
			$retirements = [];
			foreach (array_keys($keys) as $key)
			{
				if ($budget->remainingMs() <= self::RETIREMENT_WRITE_RESERVE_MS)
				{
					return self::unavailable('budget_expired', $key, busy: true);
				}
				$deadline = $budget->deadlineForOpen() - self::RETIREMENT_WRITE_RESERVE_MS / 1000;
				$retired = $client->retireRetained($key, $deadline);
				$receipt = $retired->isSuccess() ? $retired->getData() : [];
				$ids = $receipt['delivery_ids'] ?? null;
				if (self::isVerifiedNotFound($retired) && $client instanceof LegacyRecoveryClientInterface)
				{
					$absent = $client->retireAbsent($key, $deadline);
					$receipt = $absent->isSuccess() ? $absent->getData() : [];
					$platform = $receipt['platformInstanceId'] ?? null;
					$expected = $this->repository->retirementAuthority()['platformId'] ?? null;
					if (($receipt['settled_absent'] ?? null) === true
						&& SignatureStatus::isPlatformInstanceId($platform) && ($expected === null || $platform === $expected))
					{
						$ids = [];
					}
				}
				if (($receipt['host_doc_key'] ?? null) !== $key || !TerminalProof::validRetainedDeliveryIds($ids))
				{
					return self::unavailable('retirement_proof_failed', $key, $retired, true);
				}
				$retirements[$key] = $ids;
			}
			$stored = $this->repository->storeHistoricalConfirmations(
				$scope['objectId'], $retirements, $scope['authority'], $scope['userId'], $budget, $validate,
			);
			if (!$stored->isSuccess())
			{
				$code = ($stored->getErrors()[0] ?? null)?->getCode();

				return self::unavailable('proof_refused', $key, $stored, in_array($code, [
					SessionRegistry::ERROR_CODE_BUSY, 'vibeoffice_lock_timeout',
				], true));
			}
			foreach ($retirements as $key => $ids)
			{
				foreach ($ids ?: [null] as $id)
				{
					self::logConfirmation('historical_recovery_confirmed', 'proof', $key, $id);
				}
			}

			return (new Result())->setData([
				'objectId' => $scope['objectId'],
				'attachedId' => $scope['access']['context']['attachedObjectId'],
				'externalLinkId' => $scope['access']['sourceType'] === 'external' ? $scope['access']['sourceId'] : null,
			]);
		}
		catch (OpeningBudgetExpired)
		{
			return self::unavailable('budget_expired', $key, busy: true);
		}
		catch (\Throwable $exception)
		{
			return self::unavailable('exception', $key, exception: $exception);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public static function tokenFromResult(Result $result): ?string
	{
		$data = $result->getErrorCollection()->getErrorByCode(self::ERROR_CONFIRMATION_REQUIRED)?->getCustomData();

		return is_string($data['token'] ?? null) ? $data['token'] : null;
	}

	public static function screenParameters(
		string $token, ?File $directFile = null, ?ShortLinkOpening $shortLink = null,
	): array
	{
		$previewFile = $directFile !== null && !$directFile->isLink() ? $directFile : null;
		$parameters = [
			'TEMPLATE' => 'cloud-error',
			'OPEN_FAILURE_KIND' => 'closed_outcome_unknown',
			'CONNECTING_FILE_NAME' => (string)$directFile?->getName(),
			'SAVED_VERSION_PREVIEW_FILE' => $previewFile,
		];
		$url = $shortLink?->getCanonicalUrl()
			?? (string)UrlManager::getInstance()->create('disk.controller.vibeoffice.confirmClosedOutcome');
		$parameters['CLOSED_OUTCOME_CONFIRMATION'] = [
			'url' => $url,
			'post' => [self::TOKEN_FIELD => $token, 'sessid' => bitrix_sessid()],
		];

		return $parameters;
	}

	private static function matchesShortLink(array $scope, ?ShortLinkOpening $opening): bool
	{
		if ($scope['access']['sourceType'] !== 'unified')
		{
			return $opening === null;
		}

		return $opening !== null && $opening->getVersion() === null
			&& (int)$opening->getExternalLink()->getId() === $scope['access']['sourceId']
			&& (int)$opening->getFile()->getRealObjectId() === $scope['objectId'];
	}

	private static function signToken(array $scope): string
	{
		return (new Signer())->sign(base64_encode(Json::encode($scope)), self::TOKEN_SALT);
	}

	private static function placementFingerprint(?Result $response): ?string
	{
		$recovery = $response?->getData()['recovery'] ?? null;
		if ($response === null || !$response->isSuccess() || !is_array($recovery)
			|| ($recovery['kind'] ?? null) !== 'closed_outcome_unknown'
			|| !is_string($recovery['editor_key'] ?? null) || !is_int($recovery['rev'] ?? null))
		{
			return null;
		}

		return hash('sha256', Json::encode([$recovery['editor_key'], $recovery['rev']]));
	}

	private static function isVerifiedNotFound(Result $result): bool
	{
		$data = ($result->getErrors()[0] ?? null)?->getCustomData();

		return count($result->getErrors()) === 1 && is_array($data)
			&& ($data['responseVerified'] ?? null) === true
			&& ($data['httpStatus'] ?? null) === 404 && ($data['platformCode'] ?? null) === 'not_found';
	}

	private static function wasRetired(
		RetainedRetirementClientInterface $client,
		string $key,
		OpeningBudget $budget,
	): bool
	{
		if (!($client instanceof SaveRecoveryClientInterface) || $budget->remainingMs() <= 0)
		{
			return false;
		}
		$response = $client->getSaveRecovery($key, $budget->deadlineForOpen());
		$data = $response->isSuccess() ? $response->getData() : [];

		// A retry still needs the signed POST receipt before changing any local generation.
		return ($data['state'] ?? null) === 'conflict' && ($data['reason'] ?? null) === 'document_key_retired';
	}

	private static function readToken(string $token): ?array
	{
		if ($token === '' || strlen($token) > self::TOKEN_MAX_LENGTH)
		{
			return null;
		}
		try
		{
			$decoded = base64_decode((new Signer())->unsign($token, self::TOKEN_SALT), true);
			$scope = $decoded === false ? null : Json::decode($decoded);
		}
		catch (\Throwable)
		{
			return null;
		}
		$userId = (int)CurrentUser::get()->getId();
		if (!is_array($scope) || ($scope['userId'] ?? null) !== $userId
			|| !is_int($scope['objectId'] ?? null) || $scope['objectId'] <= 0
			|| !is_int($scope['expiresAt'] ?? null) || $scope['expiresAt'] <= time()
			|| empty($scope['placements']) || !is_array($scope['placements']) || !is_array($scope['access'] ?? null))
		{
			return null;
		}

		return $scope;
	}

	private static function fileFingerprint(File $file): string
	{
		return hash('sha256', Json::encode([
			(int)$file->getRealObjectId(), (int)$file->getFileId(), (int)$file->getGlobalContentVersion(), $file->getEtag(),
		]));
	}

	private static function censusFingerprint(array $census): string
	{
		$baseline = [];
		foreach ($census['states'] as $key => $state)
		{
			$baseline[$key] = $state === null ? null : array_intersect_key($state, array_flip([
				'ID', 'NAMESPACE', 'CONTENT_GENERATION', 'EXPECTED_FILE_ID', 'EXPECTED_ETAG',
				'EXPECTED_CONTENT_VERSION', 'LAST_SNAPSHOT_SEQ', 'CONFLICTED', 'CONFLICT_OBJECT_ID',
				'EDIT_SCOPE_VERSION', 'EXTERNAL_LINK_ID',
			]));
			if ($baseline[$key] !== null)
			{
				ksort($baseline[$key]);
			}
		}
		ksort($baseline);

		return hash('sha256', Json::encode($baseline));
	}

	private static function unavailable(
		string $stage,
		?string $key = null,
		?Result $response = null,
		bool $busy = false,
		?\Throwable $exception = null,
	): Result
	{
		self::logConfirmation('historical_recovery_blocked', $stage, $key, response: $response, exception: $exception);

		return (new Result())->addError(new Error(
			'Editing recovery is unavailable.',
			$busy ? SessionRegistry::ERROR_CODE_BUSY : 'vibeoffice_historical_confirmation_unavailable',
		));
	}

	private static function logConfirmation(
		string $code,
		string $stage,
		?string $key,
		?int $deliveryId = null,
		?Result $response = null,
		?\Throwable $exception = null,
	): void
	{
		try
		{
			$data = ($response?->getErrors()[0] ?? null)?->getCustomData();
			LoggerProvider::get('disk.vibeoffice.state')->log(
				$code === 'historical_recovery_confirmed' ? 'info' : 'warning',
				'vibeoffice state',
				[
					'operation' => 'historical_confirmation',
					'code' => $code,
					'stage' => $stage,
					'httpStatus' => $data['httpStatus'] ?? null,
					'platformCode' => $data['platformCode'] ?? null,
					'exception_class' => $exception === null ? null : $exception::class,
					'delivery_id' => $deliveryId,
					'document_correlation_id' => DiagnosticContext::documentCorrelationId($key),
				],
			);
		}
		catch (\Throwable)
		{
			// Diagnostics must not change the confirmation result.
		}
	}
}
