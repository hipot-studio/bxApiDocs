<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Clients;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;
use Bitrix\Disk\Document\Vibeoffice\Logging\DiagnosticContext;
use Bitrix\Disk\Document\Vibeoffice\Logging\LoggerProvider;
use Bitrix\Disk\Document\Vibeoffice\SaveRecoveryLock;
use Bitrix\Disk\Document\Vibeoffice\SaveRecoveryReference;
use Psr\Log\LoggerInterface;

/**
 * Default ProtocolClient implementation over Bitrix\Main\Web\HttpClient.
 *
 * Builds the url/path/body, percent-encodes docKey/userId, signs each request via
 * Signer (4 X-VO-* headers) and maps platform status codes into a Result.
 *
 * The api-secret used by the Signer never leaves the backend (ADR invariant): it
 * is only used to compute the signature here. All calls are cross-service and run
 * outside any DB transaction.
 */
final class ProtocolClient implements
	DeliveryNudgeClientInterface,
	EditAvailabilityClientInterface,
	RevokeDeadlineClientInterface,
	LegacyRecoveryClientInterface,
	SaveRecoveryClientInterface,
	RetainedRetirementClientInterface
{
	private const EDIT_AVAILABILITY_TTL = 2;
	private const OPEN_CAPABILITIES = [
		'X-VO-Accept-Open' => 'save-refused-v1, filetype-not-editable-v1, main-state-open-v1',
	];
	/**
	 * What a build before main-state-open-v1 announced: an attempt it started stays bound to this value.
	 * The constant and the legacy fingerprint built from it can go once no such attempt can exist any more:
	 * after a release that announces main-state-open-v1 has been installed for longer than an open attempt
	 * and its pending registry row live (MaintenanceAgent::PENDING_TTL_SECONDS).
	 */
	private const LEGACY_OPEN_CAPABILITIES = 'save-refused-v1, filetype-not-editable-v1';
	private const LOGGABLE_PLATFORM_CODES = [
		'save_refused', 'doc_full', 'file_too_large', 'filetype_not_editable',
		'unsupported_filetype', 'no_capacity', 'saving_in_progress',
		'session_closing', 'open_in_progress', 'failover_in_progress', 'open_session_closed',
		'not_active', 'no_editor_session', 'editor_key_mismatch', 'open_identity_mismatch', 'stale_attempt',
		'pull_failed', 'pull_timeout', 'room_not_absent', 'open_operation_sealed', 'retirement_not_ready',
		'state_unavailable',
	];

	private string $baseUrl;
	private Signer $signer;
	/** @var (\Closure(): HttpClient)|null */
	private ?\Closure $httpClientFactory;
	private ProtocolCallContext $callContext;
	private LoggerInterface $logger;

	/**
	 * @param (\Closure(): HttpClient)|null $httpClientFactory test seam; without it
	 *        the client is built by {@see buildHttpClient()} with the production timeouts.
	 */
	public function __construct(
		string $baseUrl,
		Signer $signer,
		?AvatarSourceResolver $avatarSourceResolver = null,
		?\Closure $httpClientFactory = null,
		?ProtocolCallContext $callContext = null,
		?LoggerInterface $logger = null,
		private readonly ?\Closure $requestIdFactory = null,
	)
	{
		$this->baseUrl = rtrim($baseUrl, '/');
		$this->signer = $signer;
		$this->httpClientFactory = $httpClientFactory;
		$this->callContext = $callContext ?? new ProtocolCallContext();
		$this->logger = $logger ?? LoggerProvider::get('disk.vibeoffice.protocol');
	}

	public function open(string $docKey, array $body, ?float $deadline = null): Result
	{
		unset($body['user']['image'], $body['budget_ms']);
		if ($deadline !== null && is_finite($deadline))
		{
			$body['budget_ms'] = (int)min(2147483647, max(0, floor(($deadline - hrtime(true) / 1e9) * 1000)));
		}

		return $this->send(
			HttpClient::HTTP_POST,
			self::buildOpenPath($docKey),
			$body,
			$deadline,
			self::OPEN_CAPABILITIES,
			'/v1/documents/{docKey}/open',
			'open',
			$docKey,
		);
	}

	public function editAvailability(string $hostDocKey): Result
	{
		if (!$this->isTrustedTransport())
		{
			return $this->legacyRecoveryError('vibeoffice_untrusted_transport');
		}
		// Only the platform hint is shared. Each poll and subsequent OPEN checks the caller's grant.
		$id = OpenFingerprint::digest([$this->baseUrl, $this->signer->getKeyIdentity(), $hostDocKey]);
		$dir = '/disk/vibeoffice/edit_availability';
		$cache = Cache::createInstance(['actual_data' => true]);
		$cache->noOutput();
		$readHint = static function () use ($cache, $id, $dir): ?Result {
			if ($cache->initCache(self::EDIT_AVAILABILITY_TTL, $id, $dir))
			{
				$entry = $cache->getVars();
				if (($entry['until'] ?? 0) > microtime(true))
				{
					return (new Result())->setData($entry['hint']);
				}
			}
			return null;
		};
		$hint = $readHint();
		if ($hint !== null)
		{
			return $hint;
		}

		return SaveRecoveryLock::tryRun(
			'vo_poll_' . substr($id, 0, 48),
			'disk_vo_edit_poll',
			function () use ($cache, $id, $dir, $hostDocKey, $readHint): Result {
				// Another worker may have finished between the first miss and acquiring the lock.
				$hint = $readHint();
				if ($hint !== null)
				{
					return $hint;
				}
				$result = $this->requestEditAvailability($hostDocKey);
				if ($result->isSuccess())
				{
					$cache->forceRewriting(true);
					$cache->startDataCache(self::EDIT_AVAILABILITY_TTL, $id, $dir);
					$cache->endDataCache(['until' => microtime(true) + self::EDIT_AVAILABILITY_TTL, 'hint' => $result->getData()]);
				}
				return $result;
			},
			(new Result())->setData(['editable' => false, 'retry_after_s' => 2]),
		);
	}

	private function requestEditAvailability(string $hostDocKey): Result
	{
		$result = $this->send(
			HttpClient::HTTP_GET, '/v1/documents/' . self::encodeSegment($hostDocKey) . '/edit-availability',
			null, hrtime(true) / 1e9 + 5, route: '/v1/documents/{docKey}/edit-availability',
			operation: 'editAvailability', documentKey: $hostDocKey, expectedStatus: 200,
		);
		if (!$result->isSuccess())
		{
			return $result;
		}
		$data = $result->getData();
		$editable = $data['editable'] ?? null;
		$delay = $data['retry_after_s'] ?? null;
		if (!is_bool($editable) || !is_int($delay) || $delay < 0 || $delay > intdiv(2147483647, 1000)
			|| ($editable ? $delay !== 0 : $delay === 0))
		{
			return $this->legacyRecoveryError('vibeoffice_response_invalid');
		}
		return $result->setData(['editable' => $editable, 'retry_after_s' => $delay]);
	}

	public function getWebhookSignatureStatus(?float $deadline = null): Result
	{
		return $this->sendRecoveryRequest(
			HttpClient::HTTP_GET, '/v1/webhook-signatures/status', null, $deadline,
			'/v1/webhook-signatures/status', 'open_recovery_status',
		);
	}

	public function resolveOpenOperation(string $docKey, array $body, ?float $deadline = null): Result
	{
		return $this->sendRecoveryRequest(
			HttpClient::HTTP_POST, '/v1/documents/' . self::encodeSegment($docKey) . '/open-operations/resolve',
			$body, $deadline, '/v1/documents/{docKey}/open-operations/resolve', 'open_resolve', $docKey,
		);
	}

	public function getSaveRecovery(string $docKey, float $deadline): Result
	{
		return $this->sendSaveRecoveryRequest(HttpClient::HTTP_GET, $docKey, null, $deadline);
	}

	public function scheduleSaveRecovery(string $docKey, array $recovery, float $deadline): Result
	{
		$reference = SaveRecoveryReference::fromArray($recovery);

		return $reference === null
			? $this->invalidSaveRecovery()
			: $this->sendSaveRecoveryRequest(HttpClient::HTTP_POST, $docKey, $reference->toArray(), $deadline);
	}

	private function sendSaveRecoveryRequest(string $method, string $docKey, ?array $body, float $deadline): Result
	{
		$result = $this->sendSaveRecoveryOperation(
			$method, $docKey, $body, $deadline, '', $body === null ? 'getSaveRecovery' : 'scheduleSaveRecovery',
			expectedStatus: $body === null ? 200 : [200, 202],
		);
		if (!$result->isSuccess())
		{
			return $result;
		}
		$data = $result->getData();
		$state = $data['state'] ?? null;
		$reason = $data['reason'] ?? null;
		$reference = SaveRecoveryReference::fromArray($data['recovery'] ?? null)?->toArray();
		$receipt = SaveRecoveryReference::readCopyReceipt($data['copy_receipt'] ?? null);
		if (!is_string($reason) || $reason === '' || strlen($reason) > 64
			|| (array_key_exists('host_doc_key', $data) && $data['host_doc_key'] !== $docKey))
		{
			return $this->invalidSaveRecovery();
		}

		$valid = $body === null
			? match ($state)
			{
				'ready' => $reason === 'save_refused' && $reference !== null
					&& is_string($data['refusal_reason'] ?? null) && $data['refusal_reason'] !== ''
					&& strlen($data['refusal_reason']) <= 64,
				'pending', 'clear', 'conflict' => true,
				'preserved' => $reason === 'copy_preserved' && $receipt !== null
					&& SaveRecoveryReference::fromArray($receipt)?->toArray() === $reference,
				default => false,
			}
			: match ($state)
			{
				'pending' => $data['httpStatus'] === 202 && $reference === $body,
				'clear' => $data['httpStatus'] === 200 && $reason === 'save_applied',
				default => false,
			};
		if (!$valid)
		{
			return $this->invalidSaveRecovery();
		}

		$recovery = [
			'state' => $state,
			'reason' => $reason,
			'refusal_reason' => is_string($data['refusal_reason'] ?? null) ? $data['refusal_reason'] : null,
			'recovery' => $reference,
			'copy_available' => ($data['copy_available'] ?? null) === true,
			'copy_receipt' => $receipt,
		];
		if (is_int($data['delivery_id'] ?? null) && $data['delivery_id'] > 0)
		{
			$recovery['delivery_id'] = $data['delivery_id'];
		}
		$lastEditor = $data['last_editor'] ?? null;
		if ($body === null && is_string($lastEditor) && preg_match('/^vp1_[a-f0-9]{32}$/D', $lastEditor) === 1)
		{
			$recovery['last_editor'] = $lastEditor;
		}

		return (new Result())->setData($recovery);
	}

	public function getSaveRecoveryCopy(string $docKey, array $recovery, float $deadline): Result
	{
		$reference = SaveRecoveryReference::fromArray($recovery);
		if ($reference === null)
		{
			return $this->invalidSaveRecovery();
		}
		$result = $this->sendSaveRecoveryOperation(
			HttpClient::HTTP_POST, $docKey, $reference->toArray(), $deadline, '/copy', 'getSaveRecoveryCopy',
		);
		if (!$result->isSuccess())
		{
			return $result;
		}
		$data = $result->getData();
		$url = $data['file_url'] ?? null;
		$size = $data['size_bytes'] ?? null;
		if (!is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https'
			|| parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null
			|| !is_int($size) || $size <= 0)
		{
			return $this->invalidSaveRecovery();
		}

		return (new Result())->setData(['file_url' => $url, 'size_bytes' => $size]);
	}

	public function preserveSaveRecoveryCopy(string $docKey, array $receipt, float $deadline): Result
	{
		$receipt = SaveRecoveryReference::readCopyReceipt($receipt);
		if ($receipt === null)
		{
			return $this->invalidSaveRecovery();
		}
		$result = $this->sendSaveRecoveryOperation(
			HttpClient::HTTP_POST, $docKey, $receipt, $deadline, '/preserve', 'preserveSaveRecoveryCopy',
			expectedStatus: [200, 202],
		);
		if (!$result->isSuccess())
		{
			return $result;
		}
		$data = $result->getData();
		$reference = SaveRecoveryReference::fromArray($receipt)->toArray();
		if (SaveRecoveryReference::fromArray($data['recovery'] ?? null)?->toArray() !== $reference)
		{
			return $this->invalidSaveRecovery();
		}
		if ($data['httpStatus'] === 202 && ($data['state'] ?? null) === 'pending'
			&& ($data['reason'] ?? null) === 'snapshot_verification_pending')
		{
			return (new Result())->setData(['state' => 'pending']);
		}
		if ($data['httpStatus'] !== 200 || ($data['state'] ?? null) !== 'preserved'
			|| ($data['reason'] ?? null) !== 'copy_preserved'
			|| SaveRecoveryReference::readCopyReceipt($data['copy_receipt'] ?? null) !== $receipt)
		{
			return $this->invalidSaveRecovery();
		}

		return (new Result())->setData(['state' => 'preserved', 'copy_receipt' => $receipt]);
	}

	private function sendSaveRecoveryOperation(
		string $method,
		string $docKey,
		?array $body,
		float $deadline,
		string $suffix,
		string $operation,
		int|array $expectedStatus = 200,
	): Result
	{
		if (!$this->isTrustedTransport())
		{
			return (new Result())->addError(new Error(
				'Save recovery requires verified HTTPS.', 'vibeoffice_save_recovery_untrusted_transport',
			));
		}

		return $this->send(
			$method,
			'/v1/documents/' . self::encodeSegment($docKey) . '/save-recovery' . $suffix,
			$body,
			min($deadline, hrtime(true) / 1e9 + 2),
			route: '/v1/documents/{docKey}/save-recovery' . $suffix,
			operation: $operation,
			documentKey: $docKey,
			expectedStatus: $expectedStatus,
		);
	}

	private function invalidSaveRecovery(): Result
	{
		return (new Result())->addError(new Error('Invalid save recovery response.', 'vibeoffice_save_recovery_invalid'));
	}

	private function sendRecoveryRequest(
		string $method,
		string $path,
		?array $body,
		?float $deadline,
		string $route,
		string $operation,
		?string $documentKey = null,
	): Result
	{
		if (!$this->isTrustedTransport())
		{
			return (new Result())->addError(new Error(
				'Open recovery requires verified HTTPS.', 'open_recovery_untrusted_transport',
				['requestSent' => false, 'responseVerified' => false],
			));
		}

		return $this->send(
			$method, $path, $body, min($deadline ?? INF, hrtime(true) / 1e9 + 5),
			[], $route, $operation, $documentKey,
		);
	}

	/**
	 * Only an HTTPS endpoint vouches for the answer of a send, and only while the certificate check of the
	 * HTTP client is left on: the global http_client_options may switch the peer and name verification off
	 * for every client, and such a transport keeps its success but proves no outcome, as HTTP does.
	 * Redirects are never followed by {@see self::send()}.
	 */
	public function isTrustedTransport(): bool
	{
		$scheme = parse_url($this->baseUrl, PHP_URL_SCHEME);
		$host = parse_url($this->baseUrl, PHP_URL_HOST);
		$defaults = Configuration::getValue('http_client_options');
		$verificationDisabled = is_array($defaults) && ($defaults['disableSslVerification'] ?? null) === true;

		return !$verificationDisabled
			&& is_string($scheme)
			&& strtolower($scheme) === 'https'
			&& is_string($host)
			&& $host !== '';
	}

	/**
	 * Fingerprint of the open request exactly as {@see self::open()} sends it, with the egress
	 * authorization values masked and budget_ms excluded. Null when masking is ambiguous.
	 *
	 * With $legacyCapabilities it is the fingerprint the same request had in a build before
	 * main-state-open-v1, so a send of an attempt started there is still recognised.
	 */
	public function fingerprintOpen(
		string $docKey,
		array $body,
		string $sourceBinding,
		bool $legacyCapabilities = false,
	): ?string
	{
		unset($body['user']['image']);
		$rawBody = OpenFingerprint::encodeBody($body);
		$maskedBody = $rawBody === null ? null : OpenFingerprint::maskRawBody($rawBody, $body);
		if ($maskedBody === null)
		{
			return null;
		}
		$capabilities = '';
		$announced = $legacyCapabilities
			? ['X-VO-Accept-Open' => self::LEGACY_OPEN_CAPABILITIES]
			: self::OPEN_CAPABILITIES;
		foreach ($announced as $name => $value)
		{
			$capabilities .= OpenFingerprint::lengthPrefixed($name) . OpenFingerprint::lengthPrefixed($value);
		}

		// An untrusted endpoint proves no outcome whatever its address, so only the path binds its sends.
		$trusted = $this->isTrustedTransport();

		return OpenFingerprint::digest([
			HttpClient::HTTP_POST,
			($trusted ? $this->baseUrl : 'untrusted-transport') . self::buildOpenPath($docKey),
			$trusted ? strtolower((string)parse_url($this->baseUrl, PHP_URL_HOST)) : '',
			$this->signer->getKeyIdentity(),
			$capabilities,
			$sourceBinding,
			$maskedBody,
		]);
	}

	private static function buildOpenPath(string $docKey): string
	{
		return '/v1/documents/' . self::encodeSegment($docKey) . '/open';
	}

	public function upsertGrants(string $docKey, array $grants): Result
	{
		$path = '/v1/documents/' . self::encodeSegment($docKey) . '/grants';

		return $this->send(
			HttpClient::HTTP_POST,
			$path,
			$grants,
			route: '/v1/documents/{docKey}/grants',
			operation: 'upsertGrants',
			documentKey: $docKey,
		);
	}

	public function revokeGrant(
		string $docKey,
		string $userId,
		?float $deadline = null,
		bool $confirmationIfAvailable = false,
	): Result
	{
		$path = '/v1/documents/' . self::encodeSegment($docKey) . '/grants/' . self::encodeSegment($userId);

		return $this->send(
			HttpClient::HTTP_DELETE,
			$path,
			null,
			$deadline,
			extraHeaders: $confirmationIfAvailable ? ['X-VO-Revoke-Confirmation' => 'if-available'] : [],
			route: '/v1/documents/{docKey}/grants/{userId}',
			operation: 'revokeGrant',
			documentKey: $docKey,
			confirmationSubject: $confirmationIfAvailable ? $userId : null,
		);
	}

	public function revokeGrantConfirmed(string $docKey, string $subject, ?float $deadline = null): Result
	{
		$path = '/v1/documents/' . self::encodeSegment($docKey) . '/grants/' . self::encodeSegment($subject);

		return $this->send(
			HttpClient::HTTP_DELETE,
			$path,
			null,
			$deadline,
			['X-VO-Revoke-Confirmation' => '1'],
			'/v1/documents/{docKey}/grants/{userId}',
			'revokeGrantConfirmed',
			$docKey,
			$subject,
		);
	}

	public function forcesave(string $docKey, ?array $userdata): Result
	{
		$path = '/v1/documents/' . self::encodeSegment($docKey) . '/forcesave';

		return $this->send(
			HttpClient::HTTP_POST,
			$path,
			$userdata,
			route: '/v1/documents/{docKey}/forcesave',
			operation: 'forcesave',
			documentKey: $docKey,
		);
	}

	public function getSavedState(string $docKey, ?float $deadline = null): Result
	{
		return $this->requestSavedState($docKey, $deadline);
	}

	public function getSavedStateWithClosedOutcome(string $docKey, float $deadline): Result
	{
		if (!$this->isTrustedTransport())
		{
			return $this->legacyRecoveryError('vibeoffice_recovery_untrusted_transport');
		}

		return $this->requestSavedState($docKey, $deadline, true);
	}

	public function retireAbsent(string $docKey, float $deadline): Result
	{
		if (!$this->isTrustedTransport())
		{
			return $this->legacyRecoveryError('vibeoffice_recovery_untrusted_transport');
		}
		try
		{
			$result = $this->send(
				HttpClient::HTTP_POST,
				'/v1/documents/' . self::encodeSegment($docKey) . '/retire-absent',
				null,
				min($deadline, hrtime(true) / 1e9 + 1),
				route: '/v1/documents/{docKey}/retire-absent',
				operation: 'retireAbsent',
				documentKey: $docKey,
				timeoutSec: 1,
				expectedStatus: 200,
			);
		}
		catch (\Throwable)
		{
			return $this->legacyRecoveryError('vibeoffice_transport_unknown');
		}
		if (!$result->isSuccess())
		{
			return $result;
		}
		$data = $result->getData();
		if (($data['contract'] ?? null) !== 'retire-absent-v1'
			|| ($data['host_doc_key'] ?? null) !== $docKey
			|| ($data['settled_absent'] ?? null) !== true)
		{
			return $this->legacyRecoveryError('vibeoffice_retire_absent_invalid');
		}

		$receipt = ['host_doc_key' => $docKey, 'settled_absent' => true];
		if (is_string($data['platformInstanceId'] ?? null))
		{
			$receipt['platformInstanceId'] = $data['platformInstanceId'];
		}

		return (new Result())->setData($receipt);
	}

	public function getRetirementReadiness(string $docKey, float $deadline): Result
	{
		if (!$this->isTrustedTransport())
		{
			return $this->legacyRecoveryError('vibeoffice_recovery_untrusted_transport');
		}
		try
		{
			$result = $this->send(
				HttpClient::HTTP_GET,
				'/v1/documents/' . self::encodeSegment($docKey) . '/retirement-readiness',
				null,
				min($deadline, hrtime(true) / 1e9 + 1),
				route: '/v1/documents/{docKey}/retirement-readiness',
				operation: 'getRetirementReadiness',
				documentKey: $docKey,
				timeoutSec: 1,
				expectedStatus: 200,
			);
		}
		catch (\Throwable)
		{
			return $this->legacyRecoveryError('vibeoffice_transport_unknown');
		}
		if (!$result->isSuccess())
		{
			return ($result->getErrors()[0] ?? null)?->getCode() === 'vibeoffice_response_invalid'
				? $this->legacyRecoveryError('vibeoffice_retirement_readiness_invalid')
				: $result;
		}

		return self::validateRetirementReadiness($docKey, $result->getData());
	}

	/** The protected transport and every consumer agree on the key, state and placement. */
	public static function validateRetirementReadiness(string $docKey, array $data): Result
	{
		$state = $data['state'] ?? null;
		$placement = $data['closed_outcome_unknown'] ?? null;
		if (($data['contract'] ?? null) !== 'retirement-readiness-v1'
			|| ($data['host_doc_key'] ?? null) !== $docKey
			|| !in_array($state, ['ready', 'busy', 'close_unproven'], true)
			|| !array_key_exists('closed_outcome_unknown', $data)
			|| ($placement !== null && ($state !== 'ready' || !self::isValidClosedOutcomePlacement($placement))))
		{
			return (new Result())->addError(new Error('Vibeoffice could not confirm document recovery.', 'vibeoffice_retirement_readiness_invalid'));
		}

		return (new Result())->setData([
			'contract' => $data['contract'],
			'host_doc_key' => $docKey,
			'state' => $state,
			'closed_outcome_unknown' => $placement === null ? null : [
				'editor_key' => $placement['editor_key'], 'rev' => $placement['rev'],
			],
		]);
	}

	public function retireRetained(string $docKey, float $deadline): Result
	{
		if (!$this->isTrustedTransport())
		{
			return $this->legacyRecoveryError('vibeoffice_recovery_untrusted_transport');
		}
		try
		{
			$result = $this->send(
				HttpClient::HTTP_POST,
				'/v1/documents/' . self::encodeSegment($docKey) . '/retire-retained',
				null,
				min($deadline, hrtime(true) / 1e9 + 2),
				route: '/v1/documents/{docKey}/retire-retained',
				operation: 'retireRetained',
				documentKey: $docKey,
				expectedStatus: 200,
			);
		}
		catch (\Throwable)
		{
			return $this->legacyRecoveryError('vibeoffice_transport_unknown');
		}
		if (!$result->isSuccess())
		{
			return $result;
		}
		$data = $result->getData();
		$ids = $data['delivery_ids'] ?? null;
		if (($data['contract'] ?? null) !== 'retire-retained-v1'
			|| ($data['host_doc_key'] ?? null) !== $docKey || ($data['retired'] ?? null) !== true
			|| !is_array($ids) || !array_is_list($ids))
		{
			return $this->legacyRecoveryError('vibeoffice_retire_retained_invalid');
		}
		foreach ($ids as $id)
		{
			if (!is_int($id) || $id <= 0)
			{
				return $this->legacyRecoveryError('vibeoffice_retire_retained_invalid');
			}
		}

		$receipt = ['host_doc_key' => $docKey, 'delivery_ids' => $ids];
		if (is_string($data['platformInstanceId'] ?? null))
		{
			$receipt['platformInstanceId'] = $data['platformInstanceId'];
		}

		return (new Result())->setData($receipt);
	}

	private static function isValidClosedOutcomePlacement(mixed $placement): bool
	{
		return is_array($placement) && is_string($placement['editor_key'] ?? null)
			&& $placement['editor_key'] !== '' && strlen($placement['editor_key']) <= 255
			&& is_int($placement['rev'] ?? null) && $placement['rev'] >= 1 && $placement['rev'] <= 2_147_483_647;
	}

	private function legacyRecoveryError(string $code): Result
	{
		return (new Result())->addError(new Error('Vibeoffice could not confirm document recovery.', $code));
	}

	private function requestSavedState(string $docKey, ?float $deadline, bool $includeClosedOutcome = false): Result
	{
		$path = '/v1/documents/' . self::encodeSegment($docKey) . '/saved-state';
		try
		{
			$result = $this->send(
				HttpClient::HTTP_GET,
				$path,
				null,
				$deadline === null ? null : min($deadline, hrtime(true) / 1e9 + 1),
				route: '/v1/documents/{docKey}/saved-state',
				operation: 'getSavedState',
				documentKey: $docKey,
				timeoutSec: 1,
				rawQuery: $includeClosedOutcome ? 'include_closed_outcome=1' : '',
				expectedStatus: $includeClosedOutcome ? 200 : null,
			);
		}
		catch (\Throwable)
		{
			return (new Result())->addError(new Error(
				'Vibeoffice saved-state request failed.',
				'vibeoffice_transport_unknown',
			));
		}
		if (!$result->isSuccess())
		{
			return $result;
		}

		$data = $result->getData();
		$hasReopenFromHost = array_key_exists('reopen_from_host', $data);
		$reopenFromHost = $data['reopen_from_host'] ?? false;
		if (($data['contract'] ?? null) !== 'saved-state-v1'
			|| !is_bool($data['ready'] ?? null)
			|| ($hasReopenFromHost && !is_bool($data['reopen_from_host']))
			|| ($data['ready'] && $reopenFromHost)
			|| ($data['host_doc_key'] ?? null) !== $docKey
			|| !array_key_exists('editor_key', $data)
			|| !array_key_exists('rev', $data)
			|| ($data['editor_key'] !== null && !is_string($data['editor_key']))
			|| ($data['rev'] !== null && !is_int($data['rev']))
			|| (($data['ready'] || $reopenFromHost) && (
				!is_string($data['editor_key']) || $data['editor_key'] === ''
				|| !is_int($data['rev']) || $data['rev'] <= 0
			))
		)
		{
			return (new Result())->addError(new Error(
				'Invalid Vibeoffice saved-state response.',
				'vibeoffice_saved_state_invalid',
			));
		}

		$outcome = [
			'ready' => $data['ready'],
			'editor_key' => $data['editor_key'],
			'rev' => $data['rev'],
		] + ($hasReopenFromHost ? ['reopen_from_host' => $reopenFromHost] : []);
		if ($includeClosedOutcome && isset($data['platformInstanceId']))
		{
			$outcome['platformInstanceId'] = $data['platformInstanceId'];
		}
		if ($includeClosedOutcome && array_key_exists('recovery', $data))
		{
			$recovery = $data['recovery'];
			if (!self::isValidClosedOutcomePlacement($recovery) || $data['ready'] || $reopenFromHost
				|| ($recovery['kind'] ?? null) !== 'closed_outcome_unknown'
				|| ($data['editor_key'] !== null && $data['editor_key'] !== $recovery['editor_key'])
				|| ($data['rev'] !== null && $data['rev'] !== $recovery['rev']))
			{
				return $this->legacyRecoveryError('vibeoffice_saved_state_invalid');
			}
			$outcome['recovery'] = [
				'kind' => $recovery['kind'], 'editor_key' => $recovery['editor_key'], 'rev' => $recovery['rev'],
			];
		}

		return (new Result())->setData($outcome);
	}

	public function forcesaveWithinDeadline(string $docKey, ?array $userdata, float $deadline): Result
	{
		$path = '/v1/documents/' . self::encodeSegment($docKey) . '/forcesave';

		return $this->send(
			HttpClient::HTTP_POST,
			$path,
			$userdata,
			$deadline,
			route: '/v1/documents/{docKey}/forcesave',
			operation: 'forcesave',
			documentKey: $docKey,
		);
	}

	public function nudgeDeliveries(string $hostDocKey, string $event, float $deadline): Result
	{
		if (!in_array($event, [self::FILE_RESTORED, self::FILE_DELETED], true))
		{
			return (new Result())->addError(new Error('Unknown Vibeoffice delivery nudge event.', 'vibeoffice_nudge_event'));
		}

		try
		{
			return $this->send(
				HttpClient::HTTP_POST,
				'/v1/documents/' . self::encodeSegment($hostDocKey) . '/deliveries/nudge',
				['event' => $event],
				$deadline,
				route: '/v1/documents/{docKey}/deliveries/nudge',
				operation: 'nudgeDeliveries',
				documentKey: $hostDocKey,
				expectedStatus: 200,
			);
		}
		catch (\Throwable)
		{
			return (new Result())->addError(new Error('Vibeoffice server is not available.', 'vibeoffice_transport_unknown'));
		}
	}

	public function updateMeta(string $docKey, string $title): Result
	{
		$path = '/v1/documents/' . self::encodeSegment($docKey) . '/meta';

		return $this->send(
			HttpClient::HTTP_POST,
			$path,
			['title' => $title],
			route: '/v1/documents/{docKey}/meta',
			operation: 'updateMeta',
			documentKey: $docKey,
		);
	}

	public function convert(array $body): Result
	{
		return $this->send(HttpClient::HTTP_POST, '/v1/convert', $body, route: '/v1/convert', operation: 'convert');
	}

	public function signVersionUrls(string $docKey, array $body): Result
	{
		$path = '/v1/documents/' . self::encodeSegment($docKey) . '/versions/sign-urls';

		return $this->send(
			HttpClient::HTTP_POST,
			$path,
			$body,
			route: '/v1/documents/{docKey}/versions/sign-urls',
			operation: 'signVersionUrls',
			documentKey: $docKey,
		);
	}

	/**
	 * Percent-encodes a single path segment so that "/" becomes "%2F"
	 * (RFC 3986; rawurlencode does not turn spaces into "+").
	 */
	private static function encodeSegment(string $segment): string
	{
		return rawurlencode($segment);
	}

	/**
	 * Encodes the body, signs the request and sends it through HttpClient.
	 *
	 * @param string $method HTTP method exactly as it goes on the wire
	 * @param string $escapedPath percent-encoded path exactly as it goes on the wire
	 * @param array|null $body payload, or null for a body-less request (e.g. DELETE)
	 */
	private function send(
		string $method,
		string $escapedPath,
		?array $body,
		?float $deadline = null,
		array $extraHeaders = [],
		string $route = '',
		string $operation = '',
		?string $documentKey = null,
		?string $confirmationSubject = null,
		?int $timeoutSec = null,
		string $rawQuery = '',
		int|array|null $expectedStatus = null,
	): Result
	{
		$startedAt = hrtime(true);
		$attempt = $operation === 'open'
			? $this->callContext->currentOpenAttempt()
			: $this->callContext->nextAttempt($operation);
		$requestSent = false;
		$httpStatus = null;
		$platformError = null;
		$diagnosticResult = 'not_sent';
		$diagnosticCode = 'protocol_exception';
		$thrown = false;
		$http = null;
		$requestId = null;
		$openingBudgetMs = null;
		try
		{
			$result = new Result();
			if ($deadline !== null && (!is_finite($deadline) || $deadline - hrtime(true) / 1e9 < 0.001))
			{
				$diagnosticCode = 'vibeoffice_open_deadline';

				return $result->addError(new Error(
					'Vibeoffice opening deadline exceeded.',
					'vibeoffice_open_deadline',
					['requestSent' => false, 'responseVerified' => false],
				));
			}

			if ($body === null)
			{
				$rawBody = '';
			}
			else
			{
				try
				{
					$rawBody = Json::encode($body);
				}
				catch (\Throwable $e)
				{
					if ($operation === 'open')
					{
						$diagnosticCode = 'request_encode_failed';

						return $result->addError(new Error(
							'Could not encode Vibeoffice open request.',
							$diagnosticCode,
							['requestSent' => false, 'responseVerified' => false],
						));
					}
					if (!$e instanceof ArgumentException)
					{
						throw $e;
					}

					$diagnosticCode = 'request_encode_failed';

					return $result->addError(new Error($e->getMessage()));
				}
			}

			$ts = time();
			$nonce = Signer::generateNonce();
			$headers = $this->signer->buildHeaders($method, $escapedPath, $rawQuery, $rawBody, $ts, $nonce);
			$http = $this->httpClientFactory === null
				? $this->buildHttpClient($deadline) : ($this->httpClientFactory)($deadline);
			$http->setRedirect(false);
			if ($timeoutSec !== null)
			{
				$http->setTimeout($timeoutSec);
				$http->setStreamTimeout($timeoutSec);
			}
			foreach ($headers as $name => $value)
			{
				$http->setHeader($name, $value);
			}
			foreach ($extraHeaders as $name => $value)
			{
				$http->setHeader($name, $value);
			}

			$url = $this->baseUrl . $escapedPath . ($rawQuery === '' ? '' : '?' . $rawQuery);
			$entityBody = $rawBody === '' ? null : $rawBody;
			try
			{
				$http->getRequestHeaders()->delete('X-VO-Request-ID');
				$id = $this->requestIdFactory === null
					? DiagnosticContext::createTraceId() : ($this->requestIdFactory)();
				if (is_string($id)
					&& preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $id) === 1)
				{
					$http->setHeader('X-VO-Request-ID', $id);
					$requestId = $id;
				}
			}
			catch (\Throwable)
			{
				// Passive correlation must not prevent a platform request.
			}
			$openingBudgetMs = $deadline === null ? null
				: (int)min(2147483647, max(0, floor(($deadline - hrtime(true) / 1e9) * 1000)));
			$requestSent = null;
			$querySucceeded = $http->query($method, $url, $entityBody) !== false;
			$statusAfterQuery = $querySucceeded ? (int)$http->getStatus() : 0;
			if (!$querySucceeded || $statusAfterQuery <= 0)
			{
				$diagnosticResult = 'error';
				$diagnosticCode = 'vibeoffice_transport_unknown';

				return $result->addError(new Error(
					'Vibeoffice server is not available.',
					'vibeoffice_transport_unknown',
					['responseVerified' => false],
				));
			}
			$requestSent = true;
			$httpStatus = $statusAfterQuery;
			if ($deadline !== null && hrtime(true) / 1e9 >= $deadline)
			{
				$diagnosticResult = 'error';
				$diagnosticCode = 'vibeoffice_open_deadline';

				return $result->addError(new Error(
					'Vibeoffice opening deadline exceeded.',
					'vibeoffice_open_deadline',
					['responseVerified' => false],
				));
			}

			if ($operation === 'nudgeDeliveries' && $httpStatus === 404)
			{
				$diagnosticResult = 'ok';
				$diagnosticCode = null;

				return $result;
			}

			if ($httpStatus >= 200 && $httpStatus < 300)
			{
				if ($expectedStatus !== null && !in_array($httpStatus, (array)$expectedStatus, true))
				{
					$diagnosticResult = 'error';
					$diagnosticCode = 'response_invalid';

					return $result->addError(new Error('Unexpected Vibeoffice status.', 'vibeoffice_response_invalid'));
				}
				if ($operation === 'revokeGrant' && $httpStatus === 204)
				{
					$diagnosticResult = 'ok';
					$diagnosticCode = null;

					return $result;
				}
				if ($operation === 'revokeGrant' && $confirmationSubject === null)
				{
					$diagnosticResult = 'error';
					$diagnosticCode = 'response_invalid';

					return $result->addError(new Error(
						'Vibeoffice revoke requires HTTP 204.', 'vibeoffice_revoke_unconfirmed',
					));
				}
				if ($confirmationSubject !== null)
				{
					$ack = $this->readRevokeConfirmation(
						$httpStatus, (string)$http->getResult(), $documentKey, $confirmationSubject,
					);
					if ($ack === null)
					{
						$diagnosticResult = 'error';
						$diagnosticCode = 'response_invalid';

						return $result->addError(new Error(
							'Vibeoffice revoke acknowledgement is invalid.', 'vibeoffice_revoke_unconfirmed',
						));
					}
					$diagnosticResult = 'ok';
					$diagnosticCode = null;

					return $result->setData($ack);
				}
				if ($this->isValidDiagnosticResponse($operation, (string)$http->getResult()))
				{
					$diagnosticResult = 'ok';
					$diagnosticCode = null;
				}
				else
				{
					$diagnosticResult = 'error';
					$diagnosticCode = 'response_invalid';
					if ($operation === 'nudgeDeliveries')
					{
						return $result->addError(new Error(
							'Invalid Vibeoffice delivery nudge response.', 'vibeoffice_response_invalid',
						));
					}
				}
			}
			else
			{
				$diagnosticResult = 'refused';
				$diagnosticCode = 'platform_refused';
			}

			$response = $this->handleResponse($result, $http);
			if (!$response->isSuccess())
			{
				$platformError = $response->getErrors()[0]->getCustomData();
			}
			elseif ($expectedStatus !== null)
			{
				$response->setData(['httpStatus' => $httpStatus] + $response->getData());
			}
			if (in_array($operation, ['retireAbsent', 'retireRetained'], true)
				|| ($operation === 'getSavedState' && $rawQuery === 'include_closed_outcome=1'))
			{
				$response->setData([
					'platformInstanceId' => $http->getHeaders()->get('X-VO-Platform-Instance-Id'),
				] + $response->getData());
			}

			return $response;
		}
		catch (\Throwable $e)
		{
			$thrown = true;
			$diagnosticResult = $requestSent === false ? 'not_sent' : 'error';
			$diagnosticCode = 'protocol_exception';
			if (($operation === 'open' && $requestSent === false)
				|| ($operation === 'scheduleSaveRecovery' && $requestSent === null))
			{
				return (new Result())->addError(new Error(
					'Vibeoffice transport failed before a verified response.',
					'vibeoffice_transport_unknown',
					['requestSent' => $requestSent, 'responseVerified' => false],
				));
			}

			throw $e;
		}
		finally
		{
			$level = $thrown || $diagnosticResult === 'error' ? 'error'
				: ($diagnosticResult === 'ok' ? 'info' : 'warning');
			try
			{
				if ($httpStatus === 409 && $platformError === null)
				{
					try
					{
						$platformError = [
							'platformCode' => $this->extractPlatformCode((string)$http->getResult()),
							'retryAfter' => self::parseRetryAfter($http->getHeaders()->get('Retry-After')),
						];
					}
					catch (\Throwable)
					{
						// A response received after the opening deadline is diagnostic only.
					}
				}
				$parsedCode = $platformError['platformCode'] ?? null;
				$platformCode = in_array($parsedCode, self::LOGGABLE_PLATFORM_CODES, true) ? $parsedCode : null;
				$conflictCodeState = $httpStatus === 409 && $platformError !== null
					? match (true)
					{
						$parsedCode === null => 'missing',
						$platformCode === null => 'unrecognized',
						default => 'known',
					}
					: null;
				$transport = [];
				if ($diagnosticResult !== 'ok' && $requestSent !== false)
				{
					try
					{
						$transport = $http instanceof ProtocolHttpClient ? $http->getTransportDiagnostics()
							: ProtocolHttpClient::unavailableDiagnostics($http->getError(), $requestSent !== true);
					}
					catch (\Throwable)
					{
						$transport = ProtocolHttpClient::unavailableDiagnostics([], $requestSent !== true);
					}
					$transport['opening_budget_ms'] = $openingBudgetMs;
					$transport['opening_budget_expired'] = $deadline === null ? null : hrtime(true) / 1e9 >= $deadline;
				}
				$this->logger->log($level, 'vibeoffice platform request', [
					'request_id' => $requestId,
					'method' => $method,
					'path' => $route,
					'httpStatus' => $httpStatus,
					'platformCode' => $platformCode,
					'conflict_code_state' => $conflictCodeState,
					'retry_after_s' => in_array($httpStatus, [409, 503, 504], true)
						? ($platformError['retryAfter'] ?? null)
						: null,
					'duration_ms' => max(0, (int)floor((hrtime(true) - $startedAt) / 1e6)),
					'attempt' => $attempt,
					'result' => $diagnosticResult,
					'code' => $diagnosticCode,
					'request_sent' => $requestSent,
					'trace_id' => $this->callContext->getTraceId(),
					'document_correlation_id' => DiagnosticContext::documentCorrelationId($documentKey),
				] + $transport);
			}
			catch (\Throwable)
			{
				// Diagnostic failures do not change the platform result.
			}
		}
	}

	private function readRevokeConfirmation(
		int $status,
		string $rawResponse,
		?string $docKey,
		?string $subject,
	): ?array
	{
		if ($status !== 200)
		{
			return null;
		}
		$ack = $this->decodeBody($rawResponse);
		if (($ack['confirmation_version'] ?? null) !== 1
			|| ($ack['host_doc_key'] ?? null) !== $docKey
			|| ($ack['subject'] ?? null) !== $subject
			|| ($ack['result'] ?? null) !== 'confirmed'
			|| !array_key_exists('placement', $ack))
		{
			return null;
		}
		$placement = $ack['placement'];
		if ($placement !== null
			&& (!is_array($placement)
				|| !is_string($placement['instance_id'] ?? null)
				|| preg_match(
					'/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/Di',
					$placement['instance_id'],
				) !== 1
				|| !is_string($placement['editor_key'] ?? null) || $placement['editor_key'] === ''
				|| !is_int($placement['rev'] ?? null) || $placement['rev'] < 0))
		{
			return null;
		}

		return $ack;
	}

	private function isValidDiagnosticResponse(string $operation, string $rawResponse): bool
	{
		if ($operation === 'nudgeDeliveries')
		{
			$data = $this->decodeBody($rawResponse);

			return ($data['contract'] ?? null) === 'delivery-nudge-v1'
				&& is_int($data['nudged'] ?? null)
				&& $data['nudged'] >= 0;
		}

		if ($rawResponse === '')
		{
			return $operation !== 'open';
		}
		try
		{
			$decoded = json_decode($rawResponse, flags: JSON_THROW_ON_ERROR);
		}
		catch (\JsonException)
		{
			return false;
		}
		if ($operation === 'open')
		{
			return $decoded instanceof \stdClass
				&& isset($decoded->config)
				&& $decoded->config instanceof \stdClass
				&& get_object_vars($decoded->config) !== [];
		}

		return $decoded instanceof \stdClass || is_array($decoded);
	}

	private function handleResponse(Result $result, HttpClient $http): Result
	{
		$status = (int)$http->getStatus();

		if ($status >= 200 && $status < 300)
		{
			$result->setData($this->decodeBody((string)$http->getResult()));

			return $result;
		}

		$retryAfter = self::parseRetryAfter($http->getHeaders()->get('Retry-After'));

		return $result->addError($this->mapError($status, (string)$http->getResult(), $retryAfter));
	}

	/**
	 * Reads Retry-After as delay-seconds only: an HTTP-date, any non-numeric value
	 * and a non-positive delay all give null. An upper bound belongs to the retry
	 * policy, not to the transport.
	 */
	private static function parseRetryAfter(mixed $headerValue): ?int
	{
		if (!is_string($headerValue))
		{
			return null;
		}

		$delaySeconds = trim($headerValue);
		if (preg_match('/^[0-9]+$/D', $delaySeconds) !== 1)
		{
			return null;
		}

		$seconds = (int)$delaySeconds;

		return $seconds > 0 ? $seconds : null;
	}

	/**
	 * Decodes a successful JSON response body into an array, tolerant of an empty
	 * or non-JSON body (returns an empty array).
	 */
	private function decodeBody(string $rawResponse): array
	{
		if ($rawResponse === '')
		{
			return [];
		}

		try
		{
			$decoded = Json::decode($rawResponse);
		}
		catch (ArgumentException $e)
		{
			return [];
		}

		return is_array($decoded) ? $decoded : [];
	}

	/**
	 * Maps a platform HTTP status (and optional JSON error code in the body)
	 * into a human-readable Bitrix\Main\Error.
	 *
	 * The status, the platform code and the retry delay also go into the error
	 * custom data (DTO-OPENERR) - that structure, and not the message, is what the
	 * controller branches on. The `Code: ...` suffix stays in the message for the logs
	 * and for the callers that still parse it.
	 */
	private function mapError(int $status, string $rawResponse, ?int $retryAfter): Error
	{
		$platformCode = $this->extractPlatformCode($rawResponse);

		$message = match ($status)
		{
			401 => 'Vibeoffice authentication failed (invalid key, replay, bad signature or timestamp skew).',
			403 => 'Vibeoffice access denied: no grant.',
			409 => 'Vibeoffice request conflict (operation in progress or document is full).',
			413 => 'Vibeoffice payload is too large.',
			422 => 'Vibeoffice rejected the request as unprocessable.',
			502 => 'Vibeoffice bad gateway.',
			503 => 'Vibeoffice service is unavailable.',
			default => 'Vibeoffice server returned an error. Status ' . $status . '.',
		};

		if ($platformCode !== null)
		{
			$message .= ' Code: ' . $platformCode . '.';
		}

		$data = [
			'responseVerified' => true,
			'httpStatus' => $status,
			'platformCode' => $platformCode,
			'retryAfter' => $retryAfter,
		];
		if ($status === 422 && $platformCode === 'unsupported_filetype')
		{
			$envelope = $this->decodePlatformError($rawResponse)['error'] ?? null;
			if (
				is_array($envelope)
				&& ($envelope['code'] ?? null) === 'unsupported_filetype'
				&& ($envelope['reason'] ?? null) === 'filetype_mismatch'
			)
			{
				$data['platformReason'] = 'filetype_mismatch';
			}
		}

		if ($status === 409 && $platformCode === 'retirement_not_ready')
		{
			$envelope = $this->decodePlatformError($rawResponse)['error'] ?? null;
			$valid = $this->isTrustedTransport() && is_array($envelope)
				&& ($envelope['code'] ?? null) === 'retirement_not_ready';
			$reason = $valid ? ($envelope['reason'] ?? null) : null;
			$state = match (true)
			{
				!$valid => 'invalid',
				!array_key_exists('reason', $envelope) => 'missing',
				in_array($reason, ['close_unproven', 'busy', 'state_changed'], true) => 'known',
				default => 'invalid',
			};
			$data += [
				'retirementEnvelopeValid' => $valid,
				'retirementReasonState' => $state,
				'platformReason' => $state === 'known' ? $reason : null,
			];
		}

		return new Error($message, $status, $data);
	}

	/**
	 * Extracts the platform error code from the JSON response body, if present.
	 * The platform wraps it into an `{"error": {"code": ...}}` envelope; the flat
	 * shape stays supported. Tolerant of non-JSON or unexpected shapes.
	 */
	private function extractPlatformCode(string $rawResponse): ?string
	{
		$decoded = $this->decodePlatformError($rawResponse);
		if (is_array($decoded['error'] ?? null))
		{
			return self::readFirstScalar($decoded['error'], ['code', 'error_code']);
		}

		return self::readFirstScalar($decoded, ['code', 'error', 'error_code']);
	}

	private function decodePlatformError(string $rawResponse): array
	{
		if ($rawResponse === '')
		{
			return [];
		}
		try
		{
			$decoded = Json::decode($rawResponse);
		}
		catch (ArgumentException)
		{
			return [];
		}

		return is_array($decoded) ? $decoded : [];
	}

	/**
	 * @param string[] $fields
	 */
	private static function readFirstScalar(array $source, array $fields): ?string
	{
		foreach ($fields as $field)
		{
			if (isset($source[$field]) && is_scalar($source[$field]))
			{
				return (string)$source[$field];
			}
		}

		return null;
	}

	private function buildHttpClient(?float $deadline = null): HttpClient
	{
		$options = [
			'useCurl' => function_exists('curl_init'),
			'socketTimeout' => 5,
			'streamTimeout' => 10,
			'version' => HttpClient::HTTP_1_1,
		];
		if ($deadline !== null)
		{
			// Use the full operation budget; the absolute deadline still caps the transfer.
			$remainingSec = max(1, (int)ceil($deadline - hrtime(true) / 1e9));
			$options['socketTimeout'] = min(5, $remainingSec);
			$options['streamTimeout'] = $options['useCurl'] ? 0 : $remainingSec;
		}
		$http = new ProtocolHttpClient($options, $deadline);

		$http->setHeader('Content-Type', 'application/json');
		$http->setRedirect(false);

		return $http;
	}
}
