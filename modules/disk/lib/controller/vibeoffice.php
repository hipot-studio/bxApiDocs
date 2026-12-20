<?php

declare(strict_types=1);

namespace Bitrix\Disk\Controller;

use Bitrix\Disk;
use Bitrix\Disk\Document;
use Bitrix\Disk\Document\Models;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\GuestUser;
use Bitrix\Disk\ExternalLink;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Document\Vibeoffice\Clients\OpenFingerprint;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolCallContext;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClient;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClientFactory;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Cloud\CloudAutoConnectJournal;
use Bitrix\Disk\Document\Vibeoffice\ConnectingScreen;
use Bitrix\Disk\Document\Vibeoffice\ConfiguredClientOriginProvider;
use Bitrix\Disk\Document\Vibeoffice\EditorConfigResponse;
use Bitrix\Disk\Document\Vibeoffice\EditorFailureReceiver;
use Bitrix\Disk\Document\Vibeoffice\EditorFailureReport;
use Bitrix\Disk\Document\Vibeoffice\Filters\EgressUrlSignatureCheck;
use Bitrix\Disk\Document\Vibeoffice\Filters\WebhookSignatureCheck;
use Bitrix\Disk\Document\Vibeoffice\HostDocumentKey;
use Bitrix\Disk\Document\Vibeoffice\Logging\DatabaseErrorDiagnostic;
use Bitrix\Disk\Document\Vibeoffice\Logging\DiagnosticContext;
use Bitrix\Disk\Document\Vibeoffice\Logging\LoggerProvider;
use Bitrix\Disk\Document\Vibeoffice\Logging\OpenRefusalReason;
use Bitrix\Disk\Document\Vibeoffice\OpenFailureCode;
use Bitrix\Disk\Document\Vibeoffice\OpenRetryPolicy;
use Bitrix\Disk\Document\Vibeoffice\OpenAttemptState;
use Bitrix\Disk\Document\Vibeoffice\OpenRoutePolicy;
use Bitrix\Disk\Document\Vibeoffice\OpenSendRight;
use Bitrix\Disk\Document\Vibeoffice\PortalReadiness;
use Bitrix\Disk\Document\Vibeoffice\SessionRegistry;
use Bitrix\Disk\Document\Vibeoffice\SharedOpenRequest;
use Bitrix\Disk\Document\Vibeoffice\TerminalSessionFinalizer;
use Bitrix\Disk\Document\Vibeoffice\TerminalSessionFinalizerInterface;
use Bitrix\Disk\Document\Vibeoffice\Webhook\DeliveryTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\WebhookProcessor;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Access\DownloadAccess;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
use Bitrix\Disk\Internal\Service\ExternalLink\ExternalLinkOpenPolicy;
use Bitrix\Disk\Internal\Service\ExternalLink\ExternalLinkPasswordService;
use Bitrix\Disk\Internal\Service\UnifiedLink\ExternalLinkContext;
use Bitrix\Disk\Internal\Service\UnifiedLink\ShortLinkOpening;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Internals\Engine;
use Bitrix\Disk\Internals\ObjectPathTable;
use Bitrix\Disk\Public\Service\UnifiedLink\UrlGenerator;
use Bitrix\Disk\User;
use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\ActionFilter\ContentType;
use Bitrix\Main\Engine\ActionFilter\Csrf;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\Engine\JsonPayload;
use Bitrix\Main\Engine\Response;
use Bitrix\Main\Engine\Router;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Error;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Response as MainResponse;
use Bitrix\Main\UuidGenerator;
use Bitrix\Main\Web\Uri;

/**
 * Controller for the vibeoffice document editing platform.
 *
 * Parallel to {@see OnlyOffice}, but the editor config is created and signed by the
 * platform: this controller performs the server-to-server `POST /v1/documents/{docKey}/open`
 * and proxies the signed config + `vo_sess` into the browser (DTO-EDITORCONFIG). The
 * `api-secret` used to sign protocol-client calls never leaves the backend (ADR §3).
 *
 * The double rights check (`File` + `AttachedObject`) is reused exactly as in OnlyOffice
 * without weakening the security model.
 *
 * The egress endpoint streams the current Disk file content to the platform over a
 * host-signed URL; sign-urls re-signs version-history URLs through the platform.
 */
final class Vibeoffice extends Engine\Controller
{
	use Document\Vibeoffice\OpenRecoveryController;
	public const EVENT_HOST_PROBE = 'host.probe';

	/** TTL (seconds) of the host-signed egress URL the platform uses to pull the source. */
	private const EGRESS_URL_TTL = 600;
	private const SAVED_ACK_ACCEPT_HEADER = 'X-VO-Accept-Ack';
	private const SAVED_ACK_PROTOCOL = 'saved-apply-v1';


	/**
	 * Hard cap on version descriptors accepted per signVersionUrls call. The version-history
	 * panel deals in tens of versions; a larger array is bogus/abusive input. Bounds both the
	 * batch version load and the platform sign-urls payload.
	 */
	private const MAX_VERSIONS_PER_REQUEST = 100;

	/** Logger id of the open journal (ALG-RETRY); `.settings.php` configures its sink by this id. */
	private const OPEN_LOGGER_ID = 'disk.vibeoffice.open';

	/** A named-lock timeout of {@see Document\Vibeoffice\DocumentStateRepository}. */
	private const LOCK_TIMEOUT_ERROR_CODE = 'vibeoffice_lock_timeout';

	/**
	 * The temporary class of the host half of the open path, the counterpart of
	 * {@see OpenRetryPolicy::TEMPORARY_PLATFORM_CODES}: a timeout of the named lock of the document, a
	 * state transaction that did not go through, and a write of the metadata of the open that lost to a
	 * save of the same document. Every one of them means the document is busy right now, so the reader
	 * gets the screen of the branch of saving with a button of retry - the same answer the temporary
	 * refusals of the platform earn. A refusal of the registry that repeating cannot cure - a UUID bound
	 * to another session, a reservation that expired - keeps its own code and the generic screen.
	 * So does a transport failure without a verified answer: the open-error screen, its reservation
	 * stays pending for the next open to resume.
	 */
	private const TEMPORARY_HOST_CODES = [
		self::LOCK_TIMEOUT_ERROR_CODE,
		'vibeoffice_state_failed',
		SessionRegistry::ERROR_CODE_BUSY,
		'open_recovery_pending',
	];

	private const TERMINAL_OPEN_CODES = [
		'open_access_revoked',
		'open_session_expired',
		'open_session_closed',
		'open_identity_mismatch',
		'save_refused',
	];

	/** Value of `editor.ui.shell` of the open-body: the VibeOffice design of the DS image. */
	private const EDITOR_UI_SHELL = 'vibeoffice';

	private ?DocumentSession $openedDocumentSession = null;
	private ?\stdClass $openObservationScope = null;
	private bool $ownsEngineOpenObservationScope = false;
	private bool $observedLoadAction = false;
	private bool $openLoadActionStarted = false;
	private ?\stdClass $webhookObservationScope = null;
	private ?Document\Vibeoffice\Logging\WebhookRefusalLogLimiter $webhookRefusalLogLimiter = null;
	private ?Result $capacityFallbackOutcome = null;
	private ?Result $capacitySourceFailure = null;
	private ?Result $originalOpenFailure = null;
	private bool $originalRecoveryRetry = false;
	private bool $canRecoverOriginal = true;
	private ?string $viewFallbackReason = null;
	private array $registeredOpenAttempts = [];
	private ?UnifiedLinkAccessLevel $unifiedLinkAccessLevel = null;
	/**
	 * The checked source of a short opening, handed in by the server render of the editor for one config of the
	 * unified link: never a parameter of an action, since that config is open to AJAX as well.
	 */
	private ?ShortLinkOpening $shortLinkOpening = null;
	private ?ExternalLink $classicLinkSource = null;

	private array $trustedOpening = [];
	private ?string $requestedOpenMode = null;

	/**
	 * Finalizations of open attempts made by this very controller, keyed by the Result of the open that
	 * produced them: the only proof a cancellation accepts. A Result built elsewhere is never in it.
	 */
	private ?\WeakMap $openFinalizations = null;

	// The 30-second opening ceiling was approved by the ROL-102 owner in #262137.
	private ?Document\Vibeoffice\OpeningBudget $openingBudget = null;

	public static function createOpenObservationScope(string $owner): \stdClass
	{
		$scope = new \stdClass();
		$scope->owner = $owner;
		$scope->startedAt = hrtime(true);
		$scope->attempts = 0;
		$scope->closedRecoveryOutstanding = null;
		$scope->documentSession = null;
		$scope->replacedSessionId = null;
		$scope->platformSessionId = null;
		$scope->diagnosticContext = null;
		$scope->diagnosticContextInitialized = false;
		$scope->userId = null;
		$scope->result = null;
		$scope->code = null;
		$scope->emitted = false;
		$scope->configurationRequested = false;
		$scope->requestedMode = null;
		$scope->effectiveMode = null;
		$scope->routingSucceeded = false;
		$scope->pullRetry = false;
		$scope->protocolContext = new ProtocolCallContext();
		$scope->protocolContext->beginOperation('open');

		return $scope;
	}

	public function setOpenObservationScope(\stdClass $scope): void
	{
		$this->openObservationScope = $scope;
		$this->ownsEngineOpenObservationScope = false;
	}

	public function setOriginalRecoveryNavigation(bool $available, bool $retry): void
	{
		$this->canRecoverOriginal = $available && !$retry;
		$this->originalRecoveryRetry = $retry;
	}

	public function markPullRetryAttempt(): void
	{
		if ($this->openObservationScope !== null)
		{
			$this->openObservationScope->pullRetry = true;
		}
	}

	public static function markOpenObservationFailure(
		?\stdClass $scope,
		string $code,
		bool $exception = false,
	): void
	{
		if ($scope === null || (($scope->result ?? null) === 'error' && !$exception))
		{
			return;
		}
		$scope->result = $exception ? 'error' : 'refused';
		$scope->code = $code;
	}

	public static function observeOpenRefusal(?\stdClass $scope, OpenRefusalReason $reason, array $checks = []): void
	{
		$stage = $reason->stage();
		if ($scope !== null && (
			$stage === OpenRefusalReason::RESPONSE_FINALIZATION_STAGE
			|| $scope->attempts === ($scope->viewFallbackStartAttempts ?? 0)
		))
		{
			$scope->openRefusal = ['failure_stage' => $stage, 'failure_reason' => $reason->value] + $checks;
		}
	}

	private function recordOpenRefusal(OpenRefusalReason $reason, array $checks = []): void
	{
		self::observeOpenRefusal($this->openObservationScope, $reason, $checks);
	}

	private function recordOpenRegistryRefusal(
		OpenRefusalReason $reason,
		Result $result,
		SessionRegistry $registry,
	): void
	{
		$error = $this->firstOpenError($result->getErrors());
		$this->recordOpenRefusal($reason, $registry->getOpenRefusalDiagnostics($result) ?? [
			'registry_reason' => match ($error?->getCode())
			{
				self::LOCK_TIMEOUT_ERROR_CODE => 'document_lock_timeout',
				SessionRegistry::ERROR_CODE_BUSY => 'registry_busy',
				SessionRegistry::ERROR_CODE_OPEN_UNRESOLVED => 'attempt_unresolved',
				SessionRegistry::ERROR_CODE_FAILED => 'registry_failed',
				default => null,
			},
		]);
	}

	private function startOpenViewFallback(DocumentSession $source, string $reason): void
	{
		$this->viewFallbackReason = $reason;
		$scope = $this->openObservationScope;
		if ($scope !== null)
		{
			$scope->openRefusal = [];
			$scope->viewFallbackStartAttempts = $scope->attempts;
			$scope->viewFallback = [
				'fallback_reason' => $reason,
				'fallback_source_session_id' => (int)$source->getId(),
			];
		}
	}

	private function observeOpenFallbackView(DocumentSession $view): void
	{
		$scope = $this->openObservationScope;
		if (($scope->viewFallback ?? []) !== [])
		{
			$scope->documentSession = $view;
			$scope->viewFallback['fallback_view_session_id'] = (int)$view->getId();
		}
	}

	public static function finishOpenObservationScope(\stdClass $scope): void
	{
		if ($scope->emitted)
		{
			return;
		}
		$scope->emitted = true;
		$traceId = $scope->protocolContext->getTraceId();
		$scope->protocolContext->endOperation();
		$documentCorrelationId = null;
		try
		{
			if ($scope->documentSession instanceof DocumentSession)
			{
				$documentCorrelationId = DiagnosticContext::documentCorrelationId(
					HostDocumentKey::resolve($scope->documentSession),
				);
			}
		}
		catch (\Throwable)
		{
			// An unavailable document scope must not mask the open result.
		}
		if (($scope->routingSucceeded ?? false) && !($scope->configurationRequested ?? false)
			&& $scope->result === null)
		{
			return;
		}
		$result = $scope->result ?? 'error';
		$level = match ($result)
		{
			'ok' => 'info',
			'refused' => 'warning',
			default => 'error',
		};
		$session = $scope->documentSession;
		$fallback = $scope->viewFallback ?? [];
		$attemptsBeforeFallback = $scope->viewFallbackStartAttempts ?? 0;
		if ($fallback !== [])
		{
			$fallback['fallback_view_attempts'] = $scope->attempts - $attemptsBeforeFallback;
		}
		$openRefusal = $scope->openRefusal ?? [];
		$refusal = $result !== 'ok' && (
			$scope->attempts === $attemptsBeforeFallback
			|| ($openRefusal['failure_stage'] ?? null) === OpenRefusalReason::RESPONSE_FINALIZATION_STAGE
		)
			? $openRefusal
			: [];
		LoggerProvider::get(self::OPEN_LOGGER_ID)->log($level, 'vibeoffice open', [
			'result' => $result,
			'code' => $result === 'ok' ? null : ($scope->code ?? 'open_failed'),
			'attempts' => $scope->attempts,
			'closed_recovery_outstanding' => $scope->closedRecoveryOutstanding ?? null,
			'document_session_id' => $session instanceof DocumentSession ? (int)$session->getId() : null,
			'replaced_session_id' => $scope->replacedSessionId ?? null,
			'session_id' => $scope->platformSessionId,
			'report_attempt_id' => $scope->diagnosticContext['report_attempt_id'] ?? null,
			'attempt_id_source' => $scope->diagnosticContext['attempt_id_source'] ?? null,
			'load_attempt_id' => $scope->diagnosticContext['load_attempt_id'] ?? null,
			'trace_id' => $traceId,
			'document_correlation_id' => $documentCorrelationId,
			'user_id' => $scope->userId,
			'duration_ms' => max(0, (int)((hrtime(true) - $scope->startedAt) / 1_000_000)),
			'open_attempt_kind' => ($scope->pullRetry ?? false) ? 'pull_retry' : 'first',
			'requested_mode' => $scope->requestedMode ?? null,
			'effective_mode' => $result === 'ok' ? ($scope->effectiveMode ?? null) : null,
		] + $refusal + $fallback + ($scope->openRecovery ?? []));
	}

	private function beginObservedConfigAction(DocumentSession $session, callable $action): ?array
	{
		$this->initializeOpeningBudget();
		$direct = $this->openObservationScope === null;
		if ($direct)
		{
			$this->openObservationScope = self::createOpenObservationScope('direct');
		}
		$scope = $this->openObservationScope;
		$scope->configurationRequested = true;
		$scope->openRefusal = [];
		$scope->viewFallback = [];
		$scope->openRecovery = [];
		$scope->viewFallbackStartAttempts = 0;
		$scope->documentSession = $session;
		$scope->requestedMode ??= DiagnosticContext::sessionMode($session);
		$scope->effectiveMode = null;
		$userId = (int)($this->getCurrentUser()?->getId() ?? 0);
		$scope->userId ??= $userId > 0 ? $userId : null;
		try
		{
			$result = $action();
			if (is_array($result) && !$this->getErrors())
			{
				$mode = $result['openConfig']['config']['editorConfig']['mode'] ?? null;
				$scope->effectiveMode = in_array($mode, ['view', 'edit'], true) ? $mode : null;
				if (!$scope->diagnosticContextInitialized)
				{
					$openConfig = is_array($result['openConfig'] ?? null) ? $result['openConfig'] : [];
					$scope->diagnosticContext = self::createEditorDiagnosticContext($openConfig);
					$scope->diagnosticContextInitialized = true;
				}
				$result['diagnosticContext'] = $scope->diagnosticContext;
				$scope->result = 'ok';
				$scope->code = null;
			}
			elseif ($scope->result !== 'error')
			{
				self::markOpenObservationFailure($scope, $this->safeOpenErrorCode($this->getErrors()));
			}

			return $result;
		}
		catch (\Throwable $exception)
		{
			self::markOpenObservationFailure($scope, 'open_exception', true);
			throw $exception;
		}
		finally
		{
			if ($direct)
			{
				self::finishOpenObservationScope($scope);
				$this->openObservationScope = null;
			}
		}
	}

	private static function createEditorDiagnosticContext(array $openConfig): ?array
	{
		$loadAttemptId = $openConfig['load_attempt_id'] ?? null;
		if (is_string($loadAttemptId)
			&& preg_match('/\A[a-fA-F0-9]{8}-(?:[a-fA-F0-9]{4}-){3}[a-fA-F0-9]{12}\z/D', $loadAttemptId) === 1)
		{
			$loadAttemptId = strtolower($loadAttemptId);

			return [
				'failure_diagnostics_version' => 1,
				'report_attempt_id' => $loadAttemptId,
				'attempt_id_source' => 'platform',
				'load_attempt_id' => $loadAttemptId,
			];
		}

		try
		{
			$reportAttemptId = UuidGenerator::generateV4();
		}
		catch (\Throwable)
		{
			return null;
		}

		return [
			'failure_diagnostics_version' => 1,
			'report_attempt_id' => $reportAttemptId,
			'attempt_id_source' => 'portal',
			'load_attempt_id' => null,
		];
	}

	private function safeOpenErrorCode(array $errors): string
	{
		foreach ($errors as $error)
		{
			if (!$error instanceof Error)
			{
				continue;
			}
			$code = (string)$error->getCode();
			foreach (OpenFailureCode::cases() as $failure)
			{
				if ($code === $failure->value)
				{
					return $code;
				}
			}
			if (in_array($code, [
				'vibeoffice_open_deadline', 'open_access_revoked', 'open_identity_mismatch',
				'vibeoffice_session_closed', 'vibeoffice_transport_unknown',
				SessionRegistry::ERROR_CODE_OPEN_SEALED, SessionRegistry::ERROR_CODE_OPEN_ATTEMPT_MISSING,
				'connection_binding_pending', 'open_authority_mismatch', 'open_recovery_pending',
				'open_recovery_budget_exhausted', 'open_recovery_unsupported', 'open_recovery_transport_unknown',
				SessionRegistry::ERROR_CODE_OPEN_UNRESOLVED, SessionRegistry::ERROR_CODE_OPEN_EXPIRED,
				'saved_state_unknown',
			], true))
			{
				return $code;
			}
		}

		return 'open_failed';
	}

	private function isObservedConfigAction(Action $action): bool
	{
		return in_array($action->getName(), [
			'getEditorConfig', 'getEditorConfigForUnifiedLink', 'getEditorConfigForExternalLink',
		], true);
	}

	private function isObservedLoadAction(Action $action): bool
	{
		return in_array($action->getName(), [
			'loadCreateDocumentEditor', 'loadDocumentEditor', 'loadDocumentViewer',
			'loadDocumentEditorByViewSession',
		], true);
	}

	private function observedOpenErrorCode(string $fallback): string
	{
		$code = $this->safeOpenErrorCode($this->getErrors());

		return $code === 'open_failed' ? $fallback : $code;
	}

	protected function processBeforeAction(Action $action)
	{
		$this->observedLoadAction = $this->isObservedLoadAction($action);
		$this->openLoadActionStarted = false;
		if ($this->isObservedConfigAction($action) || $this->observedLoadAction)
		{
			if ($this->openObservationScope === null)
			{
				$this->openObservationScope = self::createOpenObservationScope('engine');
				$this->ownsEngineOpenObservationScope = true;
			}
			if ($this->isObservedConfigAction($action))
			{
				$this->openObservationScope->configurationRequested = true;
			}
			$this->openObservationScope->requestedMode ??= match ($action->getName())
			{
				'loadDocumentViewer' => 'view',
				'loadCreateDocumentEditor', 'loadDocumentEditor', 'loadDocumentEditorByViewSession' => 'edit',
				default => null,
			};
			$userId = (int)($this->getCurrentUser()?->getId() ?? 0);
			$this->openObservationScope->userId ??= $userId > 0 ? $userId : null;
		}
		elseif ($action->getName() === 'webhook')
		{
			$this->webhookObservationScope = $this->createWebhookObservationScope();
		}

		return parent::processBeforeAction($action);
	}

	protected function runProcessingThrowable(\Throwable $throwable)
	{
		if ($this->openObservationScope !== null)
		{
			self::markOpenObservationFailure($this->openObservationScope, 'open_exception', true);
		}
		if ($this->webhookObservationScope !== null)
		{
			$this->webhookObservationScope->result = 'error';
			$this->webhookObservationScope->code = 'webhook_exception';
		}
		parent::runProcessingThrowable($throwable);
	}

	protected function processAfterAction(Action $action, $result)
	{
		$result = parent::processAfterAction($action, $result);
		if ($action->getName() === 'getSavedRefusalReason' && count($this->errorCollection) === 1)
		{
			$customData = $this->errorCollection->getErrorByCode(Csrf::ERROR_INVALID_CSRF)?->getCustomData();
			if (is_array($customData) && is_string($customData['csrf'] ?? null) && $customData['csrf'] !== '')
			{
				$result = Response\AjaxJson::createError($this->errorCollection)->setStatus('200 OK');
			}
		}
		$scope = $this->openObservationScope;
		if ($scope !== null && $scope->result !== 'error')
		{
			if ($this->isObservedConfigAction($action))
			{
				if (is_array($result) && !$this->getErrors())
				{
					$scope->result = 'ok';
					$scope->code = null;
				}
				else
				{
					self::markOpenObservationFailure($scope, $this->observedOpenErrorCode(
						$scope->result === null ? 'open_prefilter_refused' : 'open_failed',
					));
				}
			}
			elseif ($this->isObservedLoadAction($action))
			{
				if (!$result instanceof HttpResponse || $this->getErrors() || $result->getStatus() >= 400)
				{
					self::markOpenObservationFailure($scope, $this->observedOpenErrorCode(
						$this->openLoadActionStarted ? 'open_load_refused' : 'open_prefilter_refused',
					));
				}
				elseif ($scope->result === null && !($scope->configurationRequested ?? false))
				{
					$scope->routingSucceeded = true;
				}
			}
		}

		return $result;
	}

	public function finalizeResponse(MainResponse $response)
	{
		if ($this->ownsEngineOpenObservationScope && $this->openObservationScope !== null)
		{
			$scope = $this->openObservationScope;
			if ($scope->result !== 'error' && ($response->getStatus() >= 400 || $this->getErrors()))
			{
				$fallback = $this->observedLoadAction && $this->openLoadActionStarted
					? 'open_load_refused' : ($scope->code ?? 'open_prefilter_refused');
				self::markOpenObservationFailure($scope, $this->observedOpenErrorCode($fallback));
			}
			self::finishOpenObservationScope($scope);
			$this->openObservationScope = null;
			$this->ownsEngineOpenObservationScope = false;
		}
		$closedDelivery = null;
		if ($response instanceof \Bitrix\Main\HttpResponse && $response->getStatus() === 410)
		{
			$request = Context::getCurrent()->getRequest();
			if ($request instanceof \Bitrix\Main\HttpRequest)
			{
				$closedDelivery = Document\Vibeoffice\Webhook\DepartingWindow::applyResponse($request, $response);
			}
		}
		if ($this->webhookObservationScope !== null)
		{
			if ($closedDelivery !== null)
			{
				$this->webhookObservationScope->deliveryId = $closedDelivery;
				$this->webhookObservationScope->authenticated = true;
				$this->webhookObservationScope->source = 'departing';
				$this->webhookObservationScope->code = Document\Vibeoffice\Webhook\DepartingWindow::CLOSED;
			}
			$this->finishWebhookObservationScope($response);
		}
	}

	private function createWebhookObservationScope(): \stdClass
	{
		$request = Context::getCurrent()->getRequest();
		$deliveryId = self::normalizeWebhookDeliveryId($request->getHeader(WebhookSignatureCheck::HEADER_DELIVERY));
		$event = (string)$request->getHeader(WebhookSignatureCheck::HEADER_EVENT);

		return (object)[
			'startedAt' => hrtime(true),
			'deliveryId' => $deliveryId,
			'event' => $event === '' ? null : $event,
			'result' => null,
			'code' => null,
			'deliveryOutcome' => null,
			'source' => null,
			'authenticated' => false,
			'documentCorrelationId' => null,
			'emitted' => false,
		];
	}

	private function observeWebhookDocument(array $payload): void
	{
		$scope = $this->webhookObservationScope;
		if ($scope === null || !($scope->authenticated ?? false))
		{
			return;
		}
		$scope->documentCorrelationId = null;
		try
		{
			$key = $payload['host_doc_key'] ?? null;
			$scope->documentCorrelationId = DiagnosticContext::documentCorrelationId(is_string($key) ? $key : null);
		}
		catch (\Throwable)
		{
			// Diagnostic context is optional even for a verified delivery.
		}
	}

	private static function normalizeWebhookDeliveryId(mixed $raw): ?int
	{
		if (!is_string($raw) || preg_match('/^[0-9]+$/D', $raw) !== 1)
		{
			return null;
		}
		$id = (int)$raw;
		if ($id <= 0 || (string)$id !== ltrim($raw, '0'))
		{
			return null;
		}

		return $id;
	}

	private function safeWebhookErrorCode(): string
	{
		foreach ($this->getErrors() as $error)
		{
			$code = (string)$error->getCode();
			if (in_array($code, ['invalid_http_method', 'invalid_content_type'], true))
			{
				return $code;
			}
		}

		return 'webhook_failed';
	}

	private function finishWebhookObservationScope(MainResponse $response): void
	{
		$scope = $this->webhookObservationScope;
		if ($scope->emitted)
		{
			return;
		}
		$scope->emitted = true;
		$status = $response->getStatus();
		if ($status === 401)
		{
			$scope->result = 'bad_signature';
			$scope->code = 'bad_signature';
		}
		elseif ($status >= 500)
		{
			$scope->result = 'error';
			$scope->code ??= 'webhook_failed';
		}
		elseif ($status >= 400 && !in_array($scope->result, ['deferred', 'error'], true))
		{
			$scope->result = 'refused';
			$scope->code ??= match ($status)
			{
				405 => 'invalid_http_method',
				415 => 'invalid_content_type',
				default => 'webhook_failed',
			};
		}
		elseif ($scope->result === null)
		{
			$scope->result = $this->getErrors() ? 'refused' : 'applied';
			$scope->code ??= $scope->result === 'applied' ? null : $this->safeWebhookErrorCode();
		}
		if (
			$status >= 400
			&& !($scope->authenticated ?? false)
			&& !($this->webhookRefusalLogLimiter ??= new Document\Vibeoffice\Logging\WebhookRefusalLogLimiter())->allow()
		)
		{
			$this->webhookObservationScope = null;

			return;
		}
		$level = match ($scope->result)
		{
			'applied', 'duplicate', 'ignored', 'deferred' => 'info',
			'error' => 'error',
			default => 'warning',
		};
		LoggerProvider::get('disk.vibeoffice.webhook')->log($level, 'vibeoffice webhook received', [
			'delivery_id' => $scope->deliveryId,
			'document_correlation_id' => ($scope->authenticated ?? false) && $status !== 401
				? ($scope->documentCorrelationId ?? null) : null,
			'event' => $scope->event,
			'result' => $scope->result,
			'code' => $scope->code,
			'delivery_outcome' => $scope->deliveryOutcome,
			'source' => $scope->source ?? null,
			'httpStatus' => $status,
			'duration_ms' => max(0, (int)((hrtime(true) - $scope->startedAt) / 1_000_000)),
		]);
		$this->webhookObservationScope = null;
	}

	private function initializeOpeningBudget(): void
	{
		if ($this->openingBudget === null)
		{
			$milliseconds = $this->getConfiguration()->getOpeningBudgetMs();
			if ($milliseconds > 0)
			{
				$this->openingBudget = new Document\Vibeoffice\OpeningBudget($milliseconds);
			}
		}
	}

	public function setOpeningBudget(Document\Vibeoffice\OpeningBudget $budget): void
	{
		$this->openingBudget ??= $budget;
	}

	public function getOpeningBudget(): ?Document\Vibeoffice\OpeningBudget
	{
		return $this->openingBudget;
	}

	/**
	 * The source of a short opening for the next config of the unified link: its access is then the effective
	 * right of the employee {@see ShortLinkOpening::getEffectiveAccessLevel()}. The config drops it once built.
	 */
	public function setShortLinkOpening(?ShortLinkOpening $shortLinkOpening): void
	{
		$this->shortLinkOpening = $shortLinkOpening;
	}

	public function setClassicLinkSource(?ExternalLink $externalLink): void
	{
		$this->classicLinkSource = $externalLink;
	}

	public function getOpenedDocumentSession(): ?DocumentSession
	{
		return $this->openedDocumentSession;
	}

	/** Internal request outcome; never part of an action response or error custom data. */
	public function getCapacityFallbackOutcome(): ?Result
	{
		return $this->capacityFallbackOutcome;
	}

	public function getViewFallbackReason(): ?string
	{
		return $this->viewFallbackReason;
	}

	private function resetCapacityFallback(): void
	{
		$this->capacityFallbackOutcome = null;
		$this->capacitySourceFailure = null;
		$this->originalOpenFailure = null;
		$this->viewFallbackReason = null;
		$this->registeredOpenAttempts = [];
	}

	public function getAutoWiredParameters()
	{
		return [
			new ExactParameter(
				DocumentSession::class,
				'documentSession',
				function($className, $documentSessionHash, $documentSessionId = null) {
					// Only vibeoffice sessions may enter this controller: an OnlyOffice/Flipchart
					// session hash must not be openable/transformable through the vibeoffice flow
					// (the "one document — one engine" invariant).
					$filter = [
						'=EXTERNAL_HASH' => $documentSessionHash,
						'=SERVICE' => Models\DocumentService::Vibeoffice->value,
					];
					// The hash is shared by every participant of the document, so a caller that names
					// its session by id gets exactly that row, not an arbitrary one on the same hash.
					if (is_scalar($documentSessionId) && (int)$documentSessionId > 0)
					{
						$filter['=ID'] = (int)$documentSessionId;
					}
					$session = DocumentSession::load($filter);
					if ($session === null && $this->openObservationScope?->configurationRequested)
					{
						$this->recordOpenRefusal(OpenRefusalReason::SessionMissing);
					}

					return $session;
				},
			),
		];
	}

	protected function getDefaultPreFilters()
	{
		$defaultPreFilters = parent::getDefaultPreFilters();
		$defaultPreFilters[] = new Document\Vibeoffice\Filters\VibeofficeEnabled();

		return $defaultPreFilters;
	}

	public function configureActions()
	{
		return [
			'loadDocumentEditor' => [
				'-prefilters' => [Csrf::class],
			],
			'loadDocumentEditorByViewSession' => [
				// The hash is shared by every participant of the document, so it alone must not
				// authorize the view→edit transformation: only the owner of the view session may
				// turn it into an edit session (the manager attributes the edit session to the
				// current user). Same owner+hash guard as OnlyOffice.
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
					(new Document\OnlyOffice\Filters\DocumentSessionCheck())
						->enableOwnerCheck()
						->enableHashCheck(function(){
							return Context::getCurrent()->getRequest()->get('documentSessionHash');
						})
					,
				],
			],
			'loadDocumentViewer' => [
				'-prefilters' => [Csrf::class],
			],
			'loadCreateDocumentEditor' => [
				'+prefilters' => [new HttpMethod([HttpMethod::METHOD_POST])],
			],
			'createDocument' => [
				'+prefilters' => [new HttpMethod([HttpMethod::METHOD_POST])],
			],
			// Browser-initiated: the shell-component fetches the proxied DTO-EDITORCONFIG
			// for an already-created session over a regular AJAX call (CSRF stays on).
			'getEditorConfig' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
			'reportEditorFailure' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
			'getRecoverySaveState' => [
				'+prefilters' => [new HttpMethod([HttpMethod::METHOD_POST])],
			],
			'confirmClosedOutcome' => [
				'+prefilters' => [new HttpMethod([HttpMethod::METHOD_POST])],
			],
			'getSavedRefusalReason' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
			'getSavedRefusalReasonForExternalLink' => [
				'prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
					new Csrf(false),
					new Document\Vibeoffice\Filters\VibeofficeEnabled(),
				],
			],
			'waitForSaved' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
					new ContentType([ContentType::JSON]),
				],
			],
			// Unified-link config channel: keeps the default prefilters (CSRF + user auth) — the
			// visitor is a logged-in portal user — and, like getEditorConfig above, only pins the
			// method to POST. Authorization is fail-closed inside the action via UnifiedLinkAccessService.
			'getEditorConfigForUnifiedLink' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
			// External/anonymous config channel for public (disk.external.link) office documents
			// (P8.T2, ALG-EXTERNAL-GRANT). An anonymous visitor has no portal session, so — like
			// `egress`/`webhook` — we fully replace prefilters to drop CSRF and the default user
			// authentication. The only authorization here is the ExternalLink (validity/password/
			// allowEdit) carried by the session context plus the auto-wired session hash; the
			// internal `getEditorConfig` above keeps CSRF + user-auth untouched.
			'getEditorConfigForExternalLink' => [
				'prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
					new Csrf(false),
					new Document\Vibeoffice\Filters\VibeofficeEnabled(),
				],
			],
			// Server-to-server: the platform (egress) pulls the source over a
			// host-signed URL. We fully replace prefilters (as OnlyOffice does for its
			// `download` action) to drop CSRF and the default user authentication — the
			// only authorization here is the host-side URL signature. The method is
			// pinned to GET (the platform pulls the source with a plain GET) to reduce
			// the attack surface. Deliberately NOT gated by VibeofficeEnabled: during the
			// rollback drain (ALG-DRAIN) the portal flag is already off while the platform
			// still finishes the in-flight sessions; EgressUrlSignatureCheck itself denies
			// the call when the api-secret is not configured.
			'egressDocument' => [
				'prefilters' => [
					new HttpMethod([HttpMethod::METHOD_GET]),
					new EgressUrlSignatureCheck(
						(string)$this->getConfiguration()->getApiSecret(),
						$this->getConfiguration()->getPreviousApiSecret(),
					),
				],
			],
			'signVersionUrls' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
					new ContentType([ContentType::JSON]),
				],
			],
			// Server-to-server: the platform delivers webhooks here. Fully isolated
			// prefilters (its own VO1-style HMAC over the RAW body), not shared with
			// the OnlyOffice webhook (JWT Bearer). CSRF/default user auth are dropped —
			// the only authorization is the webhook HMAC signature.
			// Deliberately NOT gated by VibeofficeEnabled: the rollback drain (ALG-DRAIN)
			// turns the portal flag off FIRST and then waits for the final `document.saved`
			// deliveries — rejecting them here (inside an HTTP-200 Engine envelope the
			// platform treats as accepted, so it never retries) would lose the unsaved
			// edits and break the ADR rollback invariant. WebhookSignatureCheck itself
			// denies the call when the webhook secret is not configured.
			'webhook' => [
				'prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
					// S2S webhook: the only authorization is the HMAC signature (WebhookSignatureCheck);
					// suppress the engine's auto-injected CSRF for a POST route in the AJAX scope.
					new Csrf(false),
					new ContentType([ContentType::JSON]),
					new Document\Vibeoffice\Filters\WebhookSignatureCheck(
						(string)$this->getConfiguration()->getWebhookSecret(),
						$this->getConfiguration()->getPreviousWebhookSecret(),
						$this->getConfiguration()->getServer(),
					),
				],
			],
		];
	}

	public function reportEditorFailureAction(JsonPayload $payload): ?array
	{
		$request = Context::getCurrent()->getRequest();
		$contentType = $request->getHeader('Content-Type');
		$raw = $payload->getRaw();
		if (
			!is_string($contentType)
			|| preg_match('/\Aapplication\/json(?:\s*;\s*charset\s*=\s*[A-Za-z0-9_-]+)?\s*\z/iD', $contentType) !== 1
			|| !is_string($raw)
			|| $raw === ''
			|| strlen($raw) > 4096
		)
		{
			$this->addError(new Error('Invalid editor failure report.', 'editor_failure_invalid_payload'));

			return null;
		}

		try
		{
			$decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
			if (!is_object($decoded))
			{
				throw new \InvalidArgumentException();
			}
			$data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
			$report = EditorFailureReport::fromArray($data);
		}
		catch (\JsonException | \InvalidArgumentException)
		{
			$this->addError(new Error('Invalid editor failure report.', 'editor_failure_invalid_payload'));

			return null;
		}

		$userId = (int)User::resolveUserId($this->getCurrentUser());
		$accepted = (new EditorFailureReceiver())->receive($report, $userId);
		if ($accepted === null)
		{
			$this->addError(new Error('Document session unavailable.', 'editor_failure_session_unavailable'));

			return null;
		}

		return ['accepted' => $accepted];
	}

	/**
	 * P5.T1 (API-WEBHOOK): receives platform webhooks (`document.saved`/`document.failover`/
	 * `document.session-closed`).
	 *
	 * The HMAC `{ts}.{rawBody}` signature, the ±300s timestamp window and the JSON
	 * content-type are already enforced by the prefilters
	 * ({@see Document\Vibeoffice\Filters\WebhookSignatureCheck}). Here we dispatch by
	 * `X-VO-Event` and de-duplicate by `X-VO-Delivery` through {@see WebhookProcessor}.
	 *
	 * We answer 2xx only AFTER the processing succeeds — for `document.saved` this means
	 * after the durable delivery receipt proves the working copy was persisted as a new Disk
	 * version. A caller that sends `X-VO-Accept-Ack: saved-apply-v1` receives that receipt;
	 * callers without the negotiation header retain the bare `{}` response.
	 * A duplicate `X-VO-Delivery` is acknowledged with 2xx without re-processing.
	 *
	 * On a malformed delivery id or body we return 400; the signature failure paths return
	 * 401 from the prefilter; on a processing failure we MUST return a non-2xx so the
	 * platform retries — the Engine error envelope alone keeps HTTP 200, which the platform
	 * would treat as accepted (event loss). The body is parsed from the RAW (already
	 * signature-verified) request, so critical webhook fields (`file_url`, `host_doc_key`,
	 * `source`, `rev`, `editor_key`) are read as sent, not through the proactive XSS filter
	 * of JsonPayload::getData().
	 */
	public function webhookAction(JsonPayload $payload): ?Response\Json
	{
		$direct = $this->webhookObservationScope === null;
		if ($direct)
		{
			$this->webhookObservationScope = $this->createWebhookObservationScope();
		}
		try
		{
			$this->webhookObservationScope->authenticated = true;

			return $this->processWebhookAction($payload);
		}
		finally
		{
			if ($direct)
			{
				$this->finishWebhookObservationScope(Context::getCurrent()->getResponse());
			}
		}
	}

	private function processWebhookAction(JsonPayload $payload): ?Response\Json
	{
		$request = Context::getCurrent()->getRequest();
		$response = Context::getCurrent()->getResponse();

		$verified = Document\Vibeoffice\Webhook\VerifiedWebhookRequest::get($request);
		$deliveryId = $verified?->deliveryId;
		$event = $verified?->event ?? '';
		if ($this->webhookObservationScope !== null)
		{
			$this->webhookObservationScope->deliveryId = $deliveryId;
			$this->webhookObservationScope->event = $event === '' ? null : $event;
		}

		if ($deliveryId === null || $event === '')
		{
			$response->setStatus('400 Bad Request');
			$this->webhookObservationScope->result = 'refused';
			$this->webhookObservationScope->code = 'invalid_delivery';
			$this->addError(new Error('Missing or invalid webhook delivery headers.', 'validation'));

			return null;
		}

		$payloadData = $this->decodeWebhookBody($verified->rawBody);
		if ($payloadData === null)
		{
			$response->setStatus('400 Bad Request');
			$this->webhookObservationScope->result = 'refused';
			$this->webhookObservationScope->code = 'invalid_payload';
			$this->addError(new Error('Malformed webhook body.', 'validation'));

			return null;
		}

		if ($event === self::EVENT_HOST_PROBE)
		{
			return new Response\Json(new \stdClass());
		}

		$this->observeWebhookDocument($payloadData);
		$supportsSavedApplyAck = $verified->ack === self::SAVED_ACK_PROTOCOL;

		try
		{
			$processor = new WebhookProcessor(supportsSavedApplyAck: $supportsSavedApplyAck, sources: $verified->sources);
			$result = $processor->process($deliveryId, $event, $payloadData);
		}
		catch (\Throwable $e)
		{
			// A thrown exception (deadlock, DB failure, etc.) would otherwise be caught by the
			// Engine and returned as an error envelope with HTTP 200 — which the platform reads
			// as accepted and never retries, silently losing the delivery. Force a non-2xx so
			// the (idempotent) delivery is retried; platform retry is bound to the HTTP status.
			$response->setStatus('500 Internal Server Error');
			$this->webhookObservationScope->result = 'error';
			$this->webhookObservationScope->code = 'webhook_exception';
			try
			{
				$database = DatabaseErrorDiagnostic::fromException($e);
				if ($database !== [])
				{
					LoggerProvider::get('disk.vibeoffice.webhook')->error('vibeoffice webhook diagnostic', [
						'operation' => 'dispatch',
						'code' => 'delivery_exception',
						'exception_class' => $e::class,
						'delivery_id' => $deliveryId,
						'event' => $event,
						'stage' => 'dispatch',
						'reason_code' => 'db_error',
						'httpStatus' => 500,
						'document_correlation_id' => $this->webhookObservationScope->documentCorrelationId,
					] + $database);
				}
			}
			catch (\Throwable)
			{
				// Diagnostics must not affect the webhook response.
			}
			$this->addError(new Error($e->getMessage(), 'processing'));

			return null;
		}

		if ($this->webhookObservationScope !== null)
		{
			$observation = $processor->getDeliveryObservation();
			$this->webhookObservationScope->result = $observation['result'];
			$this->webhookObservationScope->deliveryOutcome = $observation['outcome'];
			$this->webhookObservationScope->source = $processor->getSelectedSource()?->logKind();
		}
		if (!$result->isSuccess())
		{
			$errors = $result->getErrors();
			if (
				$event === WebhookProcessor::EVENT_SAVED
				&& $supportsSavedApplyAck
				&& count($errors) === 1
				&& $errors[0]->getCode() === WebhookProcessor::ERROR_SAVED_FILE_IN_TRASH
			)
			{
				$response->setStatus('409 Conflict');
				$this->webhookObservationScope->result = 'deferred';
				$this->webhookObservationScope->code = 'file_in_trash';
				$this->addErrors($errors);

				return null;
			}
			// Do NOT acknowledge: a bare error envelope keeps HTTP 200, which the platform
			// reads as accepted. Force a 4xx so the (idempotent) delivery is retried and the cloud
			// web server does not replace the JSON body with its 5xx page.
			$response->setStatus('409 Conflict');
			$this->webhookObservationScope->result = 'error';
			$this->webhookObservationScope->code = 'webhook_failed';
			$this->addErrors($errors);

			return null;
		}
		if ($event === WebhookProcessor::EVENT_SAVED)
		{
			$ack = $result->getData()['ack'] ?? null;
			if (!is_array($ack) || (!$supportsSavedApplyAck
				&& ($ack['outcome'] ?? null) === DeliveryTable::OUTCOME_REFUSED
				&& ($ack['reason'] ?? null) === 'file_missing'))
			{
				$response->setStatus('409 Conflict');
				$this->webhookObservationScope->result = 'error';
				$this->webhookObservationScope->code = 'vibeoffice_saved_not_applied';
				$this->addError(new Error('Saved content is not committed.', 'vibeoffice_saved_not_applied'));

				return null;
			}
			if ($supportsSavedApplyAck)
			{
				return new Response\Json(['ack' => $ack]);
			}
		}

		return new Response\Json([]);
	}

	/**
	 * Reports whether the version produced by the finished editor session is already in Disk.
	 *
	 * The platform sends `document.saved` asynchronously. The editor may close before that
	 * webhook has finished downloading and storing the new version, so the client must not open
	 * the view URL until the edit session is inactive and its newer content is in Disk.
	 */
	public function waitForSavedAction(DocumentSession $documentSession, int $documentSessionId = 0): array
	{
		// The hash is shared by every co-author, so the session of the caller is named by its id.
		if ($documentSessionId > 0)
		{
			$documentSession = $this->loadExactRefusalSession(
				$documentSessionId,
				$documentSession->getExternalHash(),
			);
		}

		$currentUserId = User::resolveUserId($this->getCurrentUser());
		if (!$documentSession?->isEdit() || !$documentSession->belongsToUser($currentUserId))
		{
			$this->addError(new Error('Could not operate by this user document session.'));

			return [];
		}

		$file = $documentSession->getFile();
		$currentContentVersion = $file ? (int)$file->getGlobalContentVersion() : null;
		$sessionContentVersion = $documentSession->getContentVersionSnapshot();

		return [
			'ready' => $currentContentVersion !== null
				&& $sessionContentVersion !== null
				&& $currentContentVersion > $sessionContentVersion
				&& $documentSession->isNonActive(),
			'contentVersion' => $currentContentVersion,
			'snapshot' => $sessionContentVersion,
		];
	}

	/**
	 * Decodes the RAW (already signature-verified) webhook body so the processor reads
	 * critical fields exactly as sent, bypassing the proactive XSS filter that
	 * {@see JsonPayload::getData()} applies (V4). Returns null on a malformed body.
	 */
	private function decodeWebhookBody(string $raw): ?array
	{
		if ($raw === '')
		{
			return null;
		}

		try
		{
			$decoded = \Bitrix\Main\Web\Json::decode($raw);
		}
		catch (\Throwable)
		{
			return null;
		}

		return is_array($decoded) ? $decoded : null;
	}

	public function createDocumentAction(
		string $typeFile,
		?Disk\Folder $targetFolder = null,
		array $analytics = [],
	): ?array
	{
		if (PortalReadiness::isConnecting())
		{
			CloudAutoConnectJournal::requestImmediateAttempt();
			Loc::loadMessages(__FILE__);
			$this->addError(new Error(
				Loc::getMessage('DISK_CONTROLLER_VIBEOFFICE_ERROR_CONNECTING'),
				'vibeoffice_connecting',
			));

			return null;
		}

		$newFile = $this->createDocument($typeFile, $targetFolder, $analytics);
		if (!$newFile)
		{
			return null;
		}

		return [
			'id' => $newFile->getId(),
			'name' => $newFile->getName(),
			'size' => $newFile->getSize(),
			'openUrl' => Driver::getInstance()->getUrlManager()->getUnifiedEditLink($newFile, [
				'additionalQueryParams' => [
					'analytics' => $analytics,
				],
			]),
		];
	}

	public function loadCreateDocumentEditorAction(
		string $typeFile,
		?Disk\Folder $targetFolder = null,
		array $analytics = [],
	): ?HttpResponse
	{
		$this->openLoadActionStarted = true;
		$this->initializeOpeningBudget();
		if (PortalReadiness::isConnecting())
		{
			return $this->connectingResponse(null, null, null);
		}

		$newFile = $this->createDocument($typeFile, $targetFolder, $analytics);
		if (!$newFile)
		{
			return null;
		}

		return $this->loadDocumentEditorAction($newFile);
	}

	private function createDocument(
		string $typeFile,
		?Disk\Folder $targetFolder = null,
		array $analytics = [],
	): ?Disk\File
	{
		$createBlankDocumentScenario = new Document\OnlyOffice\CreateBlankDocumentScenario(
			(int)($this->getCurrentUser()?->getId() ?? 0),
			Context::getCurrent()?->getLanguage(),
		);

		if ($targetFolder)
		{
			$result = $createBlankDocumentScenario->createBlank($typeFile, $targetFolder, $analytics);
		}
		else
		{
			$result = $createBlankDocumentScenario->createBlankInDefaultFolder($typeFile, $analytics);
		}

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData()['file'];
	}

	public function loadDocumentEditorAction(
		?Disk\File $object = null,
		?Disk\AttachedObject $attachedObject = null,
		int $editorMode = Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL,
	): ?HttpResponse
	{
		$this->requestedOpenMode = 'edit';
		$this->openLoadActionStarted = true;
		$this->initializeOpeningBudget();
		$directOpen = $attachedObject === null;
		// Double rights check (File + AttachedObject), identical to OnlyOffice.
		$canEdit = false;
		if ($attachedObject && !$attachedObject->canUpdate(User::resolveUserId($this->getCurrentUser())))
		{
			$attachedObject = null;
		}
		elseif ($attachedObject)
		{
			$canEdit = true;
		}

		if ($object && $attachedObject && ($object->getId() !== $attachedObject->getObjectId()))
		{
			$object = null;
		}

		if ($object && !$canEdit)
		{
			$securityContext = $object->getStorage()->getCurrentUserSecurityContext();
			if ($object->canUpdate($securityContext))
			{
				$canEdit = true;
			}
		}

		if (!$canEdit)
		{
			return $this->showNotFoundPageAction();
		}

		$file = $object ?? $attachedObject?->getFile();
		$selection = $file ? OpenRoutePolicy::select($file, null, $attachedObject) : null;
		if ($selection === null)
		{
			return $this->showNotFoundPageAction();
		}
		$type = $selection['editable']
			? DocumentSession::TYPE_EDIT
			: DocumentSession::TYPE_VIEW;

		return $this->loadDocumentEditor(
			$object,
			$selection['version'],
			$attachedObject,
			$type,
			$editorMode,
			directOpen: $directOpen,
		);
	}

	public function loadDocumentViewerAction(
		?Disk\File $object = null,
		?Disk\Version $version = null,
		?Disk\AttachedObject $attachedObject = null,
		int $editorMode = Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL,
	): ?HttpResponse
	{
		$this->requestedOpenMode = 'view';
		$this->openLoadActionStarted = true;
		$this->initializeOpeningBudget();
		if ($object && $version && $object->getId() !== $version->getObjectId())
		{
			$object = null;
		}

		if ($object === null && $version)
		{
			$object = $version->getObject();
		}

		// Double rights check (File + AttachedObject), identical to OnlyOffice.
		$canRead = false;
		$readDenied = $attachedObject && !$attachedObject->canRead(User::resolveUserId($this->getCurrentUser()));
		if ($readDenied)
		{
			$attachedObject = null;
		}
		elseif ($attachedObject && $this->isSelectedContentCoveredByAttachedObject($attachedObject, $version))
		{
			$canRead = true;
		}

		if ($object && $attachedObject && ($object->getId() !== $attachedObject->getObjectId()))
		{
			$object = null;
		}

		if ($object && !$canRead)
		{
			$securityContext = $object->getStorage()->getCurrentUserSecurityContext();
			$canRead = $object->canRead($securityContext);
			$readDenied = !$canRead;
		}

		if (!$canRead)
		{
			if ($readDenied)
			{
				$this->recordOpenRefusal(OpenRefusalReason::ReadDenied);
			}
			elseif ($object === null && $attachedObject === null)
			{
				$this->recordOpenRefusal(OpenRefusalReason::FileMissing);
			}

			return $this->showNotFoundPageAction();
		}

		$file = $object ?? $attachedObject?->getFile();
		if ($file === null)
		{
			$this->recordOpenRefusal(OpenRefusalReason::FileMissing);

			return $this->showNotFoundPageAction();
		}

		$selection = OpenRoutePolicy::select($file, $version, $attachedObject);
		if ($selection === null)
		{
			return $this->showNotFoundPageAction();
		}

		return $this->loadDocumentEditor(
			$object,
			$selection['version'],
			$attachedObject,
			DocumentSession::TYPE_VIEW,
			$editorMode,
		);
	}

	private function isSelectedContentCoveredByAttachedObject(
		Disk\AttachedObject $attachedObject,
		?Disk\Version $version,
	): bool
	{
		if ($attachedObject->isSpecificVersion())
		{
			return $version === null
				|| (int)$attachedObject->getVersionId() === (int)$version->getId();
		}

		return $version === null;
	}

	public function loadDocumentEditorByViewSessionAction(Models\DocumentSession $documentSession): ?HttpResponse
	{
		$this->requestedOpenMode = 'edit';
		$this->openLoadActionStarted = true;
		$this->initializeOpeningBudget();
		if (!$documentSession->isView())
		{
			$this->addError(new Error('Could not work with session with {edit} type.'));

			return null;
		}

		if (!$documentSession->getObject())
		{
			$this->addError(new Error("Could not find file {{$documentSession->getObjectId()}}."));
			$documentSession->delete();

			return null;
		}

		if (!$documentSession->canTransformUserToEdit($this->getCurrentUser()))
		{
			$this->addError(new Error('Could not transform document session to edit mode because lack of rights.'));

			return null;
		}

		$selection = OpenRoutePolicy::selectSession($documentSession);
		if ($selection === null || !$selection['editable'])
		{
			return $this->showNotFoundPageAction();
		}
		if (PortalReadiness::isConnecting())
		{
			return $this->connectingResponse(
				$documentSession->getFile(),
				$selection['version'],
				$documentSession->getContext()?->getAttachedObject(),
			);
		}

		$sessionManager = $this->getSessionManager();
		$sessionManager
			->setUserId((int)$this->getCurrentUser()->getId())
			->setSessionType(DocumentSession::TYPE_EDIT)
			->setSessionContext($documentSession->getContext())
			->setFile($documentSession->getFile())
			->setVersion($selection['version'])
			->setAttachedObject($documentSession->getContext()?->getAttachedObject())
		;
		$operation = Document\Vibeoffice\OpeningOperation::startedAtRequest();
		if ($sessionManager->requiresSharedAdmission())
		{
			$context = $documentSession->getContext();
			$attachment = $context?->getAttachedObject();
			$retryUrl = $this->editAdmissionRetryUrl($selection['file'], $attachment, viewSession: $documentSession);
			$operation = $this->admissionOpeningOperation($this->admissionRetryScope($retryUrl));
			$admission = $sessionManager->admitSharedEdit($this->openingBudgetForAdmission($operation));
			if (!$admission->isSuccess())
			{
				$isDirectOpen = !$documentSession->getExternalLinkId()
					&& !$context?->getExternalLinkId() && !$context?->getAttachedObjectId();

				return $this->editAdmissionFailureResponse(
					$admission, $selection['file'], $attachment, $isDirectOpen,
					viewSession: $documentSession, operation: $operation,
				);
			}
			$createdSession = $admission->getData()['session'];
		}
		else
		{
			if (!$sessionManager->lock())
			{
				$this->addError(new Error('Could not getting lock for the session.'));

				return null;
			}

			try
			{
				$createdSession = $sessionManager->findOrCreateSession();
				if (!$createdSession)
				{
					$this->addErrors($sessionManager->getErrors());

					return null;
				}
			}
			finally
			{
				$sessionManager->unlock();
			}
		}

		if ($createdSession->getId() !== $documentSession->getId())
		{
			$documentSession->delete();
		}

		$file = $createdSession->getFile();
		if (!$file)
		{
			$this->addError(new Error('Could not find the file (content).'));

			return null;
		}

		// The platform `open`/join and the DTO-EDITORCONFIG delivery happen in
		// `getEditorConfig` once the shell-component resolves; see loadDocumentEditor().
		$this->trustedOpening = [
			'channel' => 'internal',
			'objectId' => (int)$file->getId(),
			'attachedObjectId' => (int)$createdSession->getContext()?->getAttachedObjectId(),
			'versionId' => (int)$createdSession->getVersionId(),
			'type' => $createdSession->getType(),
			'editorMode' => Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL,
			'openingBudget' => $this->openingBudget?->toArray(),
			'budgetIssuedAt' => microtime(true),
			'operationStartedAt' => $operation->startedAt(),
		];

		return $this->redirectToShell($createdSession, $sessionManager->getRestrictionOutcome());
	}

	protected function loadDocumentEditor(
		?Disk\File $object,
		?Disk\Version $version,
		?Disk\AttachedObject $attachedObject,
		int $type,
		int $editorMode = Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL,
		bool $directOpen = false,
	): ?HttpResponse
	{
		if (!$object && !$attachedObject && !$version)
		{
			$this->addError(new Error('There is no file to preview.'));

			return null;
		}

		$file = $object;
		if ($version)
		{
			$file = $version->getObject();
		}
		elseif ($attachedObject)
		{
			$file = $attachedObject->getFile();
		}

		if (!$file instanceof Disk\File)
		{
			$this->addError(new Error('Could not find the file (content).'));

			return null;
		}

		$selection = OpenRoutePolicy::select($file, $version, $attachedObject);
		if ($selection === null)
		{
			return $this->showNotFoundPageAction();
		}
		if ($type === DocumentSession::TYPE_EDIT && !$selection['editable'])
		{
			$type = DocumentSession::TYPE_VIEW;
		}
		if (PortalReadiness::isConnecting())
		{
			return $this->connectingResponse($file, $selection['version'], $attachedObject);
		}

		$trackedObjectManager = Driver::getInstance()->getTrackedObjectManager();
		if ($attachedObject)
		{
			$trackedObjectManager->pushAttachedObject($this->getCurrentUser()->getId(), $attachedObject, true);
		}
		else
		{
			$trackedObjectManager->pushFile($this->getCurrentUser()->getId(), $file, true);
		}

		$documentSessionContext = Models\DocumentSessionContext::tryBuildByAttachedObject($attachedObject, $file);

		$sessionManager = $this->getSessionManager();
		$sessionManager
			->setUserId((int)$this->getCurrentUser()->getId())
			->setSessionType($type)
			->setSessionContext($documentSessionContext)
			->setFile($object)
			->setVersion($selection['version'])
			->setAttachedObject($attachedObject)
		;
		$sharedAdmission = $sessionManager->requiresSharedAdmission();
		$operation = Document\Vibeoffice\OpeningOperation::startedAtRequest();
		if ($sharedAdmission)
		{
			$retryUrl = $this->editAdmissionRetryUrl($file, $attachedObject, $editorMode);
			$operation = $this->admissionOpeningOperation($this->admissionRetryScope($retryUrl));
			$admission = $sessionManager->admitSharedEdit(
				$this->openingBudgetForAdmission($operation),
				$operation->isExhausted() ? null : Document\Vibeoffice\PullRetryMark::fromRequest($this->getRequest()),
			);
			if (!$admission->isSuccess())
			{
				return $this->editAdmissionFailureResponse(
					$admission, $file, $attachedObject, $directOpen, $editorMode, operation: $operation,
				);
			}
			$documentSession = $admission->getData()['session'];
		}
		else
		{
			if (!$sessionManager->lock())
			{
				$this->addError(new Error('Could not getting lock for the session.'));

				return null;
			}

			try
			{
				$documentSession = $sessionManager->findOrCreateSession();
				if (!$documentSession)
				{
					$this->addErrors($sessionManager->getErrors());

					return null;
				}
				$sessionManager->persistInitialEditorMode($documentSession, $editorMode);
			}
			finally
			{
				$sessionManager->unlock();
			}
		}

		$restrictionOutcome = $sessionManager->getRestrictionOutcome();

		if ($sharedAdmission && empty($admission->getData()['resumed'])
			&& $editorMode === Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_COMPACT)
		{
			$sessionManager->persistSessionMetadata($documentSession, [
				Document\Vibeoffice\DocumentSessionManager::CONTEXT_VO_EDITOR_MODE_KEY => $editorMode,
			]);
		}

		// Register after the response, in the same request that successfully created the session.
		Application::getInstance()->addBackgroundJob([Document\Vibeoffice\DrainService::class, 'register']);

		// Redirect into the editor shell-component carrying only the session id/hash (as
		// OnlyOffice does). The platform `open`/join and DTO-EDITORCONFIG delivery are deferred
		// to `getEditorConfig` (below), called lazily by the shell once it loads: the `open` runs
		// once and is idempotent for a live session (platform returns `joined:true`, no re-pull).
		$this->trustedOpening = [
			'channel' => 'internal',
			'objectId' => (int)$file->getId(),
			'attachedObjectId' => (int)$attachedObject?->getId(),
			'versionId' => (int)$documentSession->getVersionId(),
			'type' => $documentSession->getType(),
			'editorMode' => $editorMode,
			'openingBudget' => $this->openingBudget?->toArray(),
			'budgetIssuedAt' => microtime(true),
			'operationStartedAt' => $operation->startedAt(),
		];

		return $this->redirectToShell($documentSession, $restrictionOutcome);
	}

	/**
	 * P3.T2 deliverable: resolves and returns the proxied DTO-EDITORCONFIG (the
	 * platform open-response: `vo_sess`, `urls{}`, verbatim `config`) for a
	 * DocumentSession already created by the load* actions.
	 *
	 * This is the backend channel the editor shell-component (frontend phase) uses
	 * to obtain the config for `@vibeoffice/helper createEditor({ openConfig })`.
	 * The platform `config` is proxied verbatim (never rebuilt) and `api-secret`
	 * never reaches the browser — only `vo_sess` + `config` do (ADR §3).
	 *
	 * Idempotency / join: calling this again on a live session re-issues the config
	 * via a platform join (`joined:true`) without re-pulling the working copy, so a
	 * repeated resolve is safe. The transient `vo_sess`/`config` are returned straight
	 * from the platform response and are NOT persisted (Q-3).
	 *
	 * @return array|null the DTO-EDITORCONFIG ({@see EditorConfigResponse::toArray()})
	 *         on success, null (with errors) otherwise. The array form is returned (not
	 *         the Jsonable object) because the Engine JSON layer serialises with raw
	 *         json_encode and would not invoke Jsonable::toArray() on a nested object.
	 */
	public function getEditorConfigAction(Models\DocumentSession $documentSession): ?array
	{
		return $this->beginObservedConfigAction(
			$documentSession,
			fn(): ?array => $this->getEditorConfigInternal($documentSession),
		);
	}

	private function getEditorConfigInternal(Models\DocumentSession $documentSession): ?array
	{
		$this->resetCapacityFallback();
		$this->openedDocumentSession = null;

		if (!$documentSession->getId())
		{
			$this->recordOpenRefusal(OpenRefusalReason::SessionMissing);

			return $this->showNotFoundConfig();
		}

		// Internal channel must not serve a session carried by an ExternalLink context: that channel
		// is getEditorConfigForExternalLinkAction, which validates the link's expiry/password/allowEdit.
		// canAccessSession→canEdit() would otherwise grant an edit config to any authenticated user with
		// the session hash, bypassing those checks (SERVICE=vibeoffice rows are auto-wired by hash).
		if ($documentSession->getContext()?->getExternalLink() instanceof ExternalLink)
		{
			$this->recordOpenRefusal(OpenRefusalReason::LinkContextMismatch);

			return $this->showNotFoundConfig();
		}

		// Re-check rights on the resolved session, do not trust the hash alone.
		$refusalReason = null;
		$checks = [];
		if (!$this->canAccessSession($documentSession, $refusalReason, $checks))
		{
			if ($refusalReason !== null)
			{
				$this->recordOpenRefusal($refusalReason, $checks);
			}

			return $this->showNotFoundConfig();
		}

		return $this->buildEditorConfig($documentSession, $this->canDownloadByCurrentUser($documentSession));
	}

	public function getRecoverySaveStateAction(
		int $documentSessionId,
		string $documentSessionHash,
		string $platformSessionId,
		?string $editorKey = null,
	): ?array
	{
		$session = $this->loadExactRefusalSession($documentSessionId, $documentSessionHash);
		$userId = User::resolveUserId($this->getCurrentUser());
		if (!$session?->isEdit() || $userId <= 0 || !$session->belongsToUser($userId))
		{
			return $this->showNotFoundConfig();
		}

		return (new Document\Vibeoffice\RecoverySaveState())->resolve(
			$session,
			$platformSessionId,
			fn(?int $shortLinkId): bool => $this->canAccessRecoverySaveState($session, $userId, $shortLinkId),
			$editorKey,
		) ?? $this->showNotFoundConfig();
	}

	private function canAccessRecoverySaveState(DocumentSession $session, int $userId, ?int $shortLinkId): bool
	{
		if ($shortLinkId !== null)
		{
			return ShortLinkOpening::canRecoverEditSession($shortLinkId, $session, $userId);
		}

		$context = $session->getContext();
		$externalLinkId = $session->getExternalLinkId() ?? $context?->getExternalLinkId();
		$link = $context?->getExternalLink();

		return $externalLinkId !== null
			? $link instanceof ExternalLink && (int)$link->getId() === $externalLinkId
				&& $link->allowEdit() && $this->canAccessExternalSession($session, $link)
			: $this->canAccessSession($session) || $this->resolveUnifiedLinkAccessLevel($session)->canEdit()
		;
	}

	public function getSavedRefusalReasonAction(int $documentSessionId, string $documentSessionHash): ?array
	{
		$documentSession = $this->loadExactRefusalSession($documentSessionId, $documentSessionHash);
		$currentUserId = User::resolveUserId($this->getCurrentUser());
		if (!$documentSession || !$documentSession->isEdit() || !$currentUserId
			|| !$documentSession->belongsToUser($currentUserId)
			|| $documentSession->getContext()?->getExternalLink() instanceof ExternalLink
			|| !$documentSession->getFile()
			|| (!$this->canAccessSession($documentSession)
				&& !$this->resolveUnifiedLinkAccessLevel($documentSession)->canEdit()))
		{
			return $this->showNotFoundConfig();
		}

		return ['reason' => DeliveryTable::findLatestSafeRefusalReason(HostDocumentKey::resolve($documentSession))];
	}

	public function getSavedRefusalReasonForExternalLinkAction(
		int $documentSessionId,
		string $documentSessionHash,
	): ?array
	{
		$documentSession = $this->loadExactRefusalSession($documentSessionId, $documentSessionHash);
		$link = $documentSession?->getContext()?->getExternalLink();
		if (!$documentSession?->isEdit() || !($link instanceof ExternalLink)
			|| !$link->allowEdit() || !$this->canAccessExternalSession($documentSession, $link))
		{
			return $this->showNotFoundConfig();
		}

		return ['reason' => DeliveryTable::findLatestSafeRefusalReason(HostDocumentKey::resolve($documentSession))];
	}

	private function loadExactRefusalSession(int $documentSessionId, string $documentSessionHash): ?DocumentSession
	{
		if ($documentSessionId <= 0 || $documentSessionHash === '')
		{
			return null;
		}
		$session = DocumentSession::loadById($documentSessionId);
		if (!$session || $session->getService() !== Models\DocumentService::Vibeoffice
			|| !hash_equals($session->getExternalHash(), $documentSessionHash))
		{
			return null;
		}

		return $session;
	}

	/**
	 * P8.T2 (ALG-EXTERNAL-GRANT): the external/anonymous config channel for public office
	 * documents opened through {@see \Bitrix\Disk\ExternalLink}.
	 *
	 * Unlike {@see self::getEditorConfigAction()}, this path never dereferences a `CurrentUser`
	 * (an anonymous visitor has none). Authorization is delegated to the ExternalLink carried by
	 * the session context — its validity/expiry, its (already validated) password and its
	 * `allowEdit()` — plus the auto-wired session hash (a second factor). The access is therefore
	 * never wider than the ExternalLink. The prefilters already dropped CSRF and the default user
	 * authentication; see {@see self::configureActions()}.
	 *
	 * Reachable only for a vibeoffice session (SERVICE='vibeoffice'), which the external-link
	 * component creates only when the resolver picked vibeoffice — i.e. only when the portal flag
	 * is on. With the flag off no such session exists, so this channel is never engaged (zero
	 * regression).
	 */
	public function getEditorConfigForExternalLinkAction(Models\DocumentSession $documentSession): ?array
	{
		return $this->beginObservedConfigAction(
			$documentSession,
			fn(): ?array => $this->getEditorConfigForExternalLinkInternal($documentSession),
		);
	}

	private function getEditorConfigForExternalLinkInternal(Models\DocumentSession $documentSession): ?array
	{
		$this->resetCapacityFallback();
		$this->openedDocumentSession = null;

		if (!$documentSession->getId())
		{
			$this->recordOpenRefusal(OpenRefusalReason::SessionMissing);

			return $this->showNotFoundConfig();
		}

		$link = $documentSession->getContext()?->getExternalLink();
		$refusalReason = OpenRefusalReason::LinkContextMismatch;
		if (!($link instanceof ExternalLink) || !$this->canAccessExternalSession($documentSession, $link, $refusalReason))
		{
			$this->recordOpenRefusal($refusalReason);
			return $this->showNotFoundConfig();
		}

		// External-link sessions bypass loadDocumentEditor, so queue registration here in the same request.
		Application::getInstance()->addBackgroundJob([Document\Vibeoffice\DrainService::class, 'register']);

		// An edit session is only admissible while the link still allows editing; otherwise it is
		// degraded to a view session (mirrors DocumentSession::canEdit and shouldDowngradeToView),
		// so the anonymous visitor never gets an edit config wider than the link.
		if ($documentSession->isEdit() && !$link->allowEdit())
		{
			$documentSession = $this->findViewSession($documentSession);
			if (!$documentSession)
			{
				$this->recordOpenRefusal(OpenRefusalReason::ViewSessionUnavailable);

				return null;
			}
		}

		return $this->buildEditorConfig(
			documentSession: $documentSession,
			canDownload: $this->canDownloadByExternalLink($documentSession, $link),
			authorizedExternalLinkId: (int)$link->getId(),
		);
	}

	/**
	 * The unified-link config channel for an internal (portal) office document opened through a
	 * unified link. This is the vibeoffice analog of the OnlyOffice unified-link shell, which builds
	 * its config inline while relying on the same {@see UnifiedLinkAccessService} for the edit/view
	 * decision ({@see \CDiskFileEditorOnlyOfficeComponent::isEditAllowed()}) and on the upstream
	 * {@see \Bitrix\Disk\Internal\Service\UnifiedLink\Render\UnifiedLinkRenderer} gate.
	 *
	 * Unlike {@see self::getEditorConfigAction()}, authorization here is NOT the direct
	 * `canUserRead/canUserEdit` on the object: a user whose access to the file comes ONLY through the
	 * unified link (no direct Disk rights) legitimately reaches this shell, and the internal channel
	 * would refuse them with a cloud-error (OnlyOffice supports this scenario — parity gap).
	 *
	 * Fail-closed: access is (re-)validated server-side against the unified-link ACL of the CURRENT
	 * user on this file via {@see UnifiedLinkAccessService::check()} — never by the session hash
	 * alone (SERVICE='vibeoffice' rows are auto-wired by hash). A Denied level yields a not-found
	 * config, so a bare session hash cannot obtain a config. The access is never wider than the
	 * unified link grants: an edit session is degraded to view when the link grants only read
	 * (mirrors {@see self::getEditorConfigForExternalLinkAction()}).
	 */
	public function getEditorConfigForUnifiedLinkAction(Models\DocumentSession $documentSession): ?array
	{
		try
		{
			return $this->beginObservedConfigAction(
				$documentSession,
				fn(): ?array => $this->getEditorConfigForUnifiedLinkInternal($documentSession),
			);
		}
		finally
		{
			$this->shortLinkOpening = null;
			$this->classicLinkSource = null;
		}
	}

	private function getEditorConfigForUnifiedLinkInternal(Models\DocumentSession $documentSession): ?array
	{
		$this->resetCapacityFallback();
		$this->openedDocumentSession = null;

		if (!$documentSession->getId())
		{
			$this->recordOpenRefusal(OpenRefusalReason::SessionMissing);

			return $this->showNotFoundConfig();
		}

		// A link-carried session requires the exact opening source supplied by the renderer.
		// Other external sessions use the external channel and its password/expiry checks.
		if ($documentSession->getContext()?->getExternalLink() instanceof ExternalLink
			&& ($this->shortLinkOpening === null
				|| (int)$this->shortLinkOpening->getExternalLink()->getId() !== (int)$documentSession->getExternalLinkId())
			&& ($this->classicLinkSource === null
				|| (int)$this->classicLinkSource->getId() !== (int)$documentSession->getExternalLinkId()))
		{
			$this->recordOpenRefusal(OpenRefusalReason::LinkContextMismatch);

			return $this->showNotFoundConfig();
		}

		$refusalReason = null;
		$accessLevel = $this->resolveConfigAccessLevel($documentSession, $refusalReason);
		if (!$accessLevel->canRead())
		{
			$this->recordOpenRefusal(
				$refusalReason ?? OpenRefusalReason::ReadDenied,
				$refusalReason === null ? ['session_can_read' => false] : [],
			);

			return $this->showNotFoundConfig();
		}

		$attachedObject = $documentSession->getContext()?->getAttachedObject();
		$attachedFile = $attachedObject?->getFile();
		$sessionFile = $documentSession->getFile();
		if ($attachedObject)
		{
			$fileMatches = $attachedFile && $sessionFile
				&& (int)$attachedFile->getRealObjectId() === (int)$sessionFile->getRealObjectId()
			;
			$coversVersion = $fileMatches
				? $this->isSelectedContentCoveredByAttachedObject($attachedObject, $documentSession->getVersion())
				: null
			;
			if ((!$fileMatches || !$coversVersion) && !$this->canReadFileByCurrentUser($documentSession))
			{
				$this->recordOpenRefusal(match (true)
				{
					!$sessionFile => OpenRefusalReason::FileMissing,
					!$attachedFile => OpenRefusalReason::AttachmentFileUnavailable,
					default => OpenRefusalReason::AttachmentMismatch,
				}, [
					'session_can_read' => true,
					'attachment_file_matches' => $fileMatches,
					'attachment_covers_version' => $coversVersion,
					'direct_can_read' => false,
				]);

				return $this->showNotFoundConfig();
			}
		}

		// An edit session is only admissible while the unified link still grants editing; otherwise it
		// is degraded to a view session (mirrors getEditorConfigForExternalLinkAction), so the user
		// never gets an edit config wider than the unified link.
		if ($documentSession->isEdit() && !$accessLevel->canEdit())
		{
			$documentSession = $this->findViewSession($documentSession);
			if (!$documentSession)
			{
				$this->recordOpenRefusal(OpenRefusalReason::ViewSessionUnavailable);

				return null;
			}
		}

		$this->unifiedLinkAccessLevel = $accessLevel;
		try
		{
			return $this->buildEditorConfig(
				documentSession: $documentSession,
				canDownload: $this->canDownloadByUnifiedLink($documentSession, $accessLevel),
			);
		}
		finally
		{
			$this->unifiedLinkAccessLevel = null;
		}
	}

	/**
	 * Resolves the unified-link access level of the current user on the session's file, delegating to
	 * the shared {@see UnifiedLinkAccessService} (the same service the OnlyOffice/vibeoffice shells and
	 * the {@see \Bitrix\Disk\Internal\Service\UnifiedLink\Render\UnifiedLinkRenderer} use). The
	 * check honours the double File + AttachedObject context. A session without a resolvable object is
	 * treated as Denied (fail-closed).
	 */
	private function resolveUnifiedLinkAccessLevel(
		DocumentSession $documentSession,
		?OpenRefusalReason &$refusalReason = null,
	): UnifiedLinkAccessLevel
	{
		$object = $documentSession->getObject();
		if (!$object)
		{
			$refusalReason = OpenRefusalReason::FileMissing;

			return UnifiedLinkAccessLevel::Denied;
		}

		$attachedObject = $documentSession->getContext()?->getAttachedObject();
		$version = $documentSession->getVersion();
		if ($documentSession->isVersion() && $version === null)
		{
			$refusalReason = OpenRefusalReason::ContentUnavailable;

			return UnifiedLinkAccessLevel::Denied;
		}

		$accessLevel = $this->getUnifiedLinkAccessService()->check($object, $attachedObject, version: $version);

		return $version !== null && $accessLevel === UnifiedLinkAccessLevel::Edit
			? UnifiedLinkAccessLevel::Read
			: $accessLevel;
	}

	/**
	 * The access a config of the unified link and the check before the open read: the effective right of the
	 * employee by the explicit classic or short source when one is handed in, the chain of the file otherwise. A source
	 * that fails its check, or one of another file or revision, is a refusal.
	 */
	private function resolveConfigAccessLevel(
		DocumentSession $documentSession,
		?OpenRefusalReason &$refusalReason = null,
	): UnifiedLinkAccessLevel
	{
		if ($this->classicLinkSource !== null)
		{
			$link = ExternalLink::loadById((int)$this->classicLinkSource->getId());
			$object = $documentSession->getObject();
			if (!$object || !$link || (int)$documentSession->getExternalLinkId() !== (int)$link->getId()
				|| (int)$documentSession->getContext()?->getExternalLinkId() !== (int)$link->getId()
				|| !$this->canOpenExternalLinkByPortalPolicy($link))
			{
				$refusalReason = OpenRefusalReason::LinkContextMismatch;

				return UnifiedLinkAccessLevel::Denied;
			}

			return $this->getUnifiedLinkAccessService()->check(
				$object, $documentSession->getContext()?->getAttachedObject(),
				userId: (int)$this->getCurrentUser()?->getId(), externalLink: $link,
				version: $documentSession->getVersion(),
			);
		}
		if ($this->shortLinkOpening === null)
		{
			return $this->resolveUnifiedLinkAccessLevel($documentSession, $refusalReason);
		}

		$object = $documentSession->getObject();
		$refusalReason = match (true)
		{
			!$object => OpenRefusalReason::FileMissing,
			(int)$object->getRealObjectId() !== (int)$this->shortLinkOpening->getFile()->getRealObjectId()
				=> OpenRefusalReason::ShortLinkFileMismatch,
			(int)$documentSession->getVersionId() !== (int)$this->shortLinkOpening->getVersion()?->getId()
				=> OpenRefusalReason::ShortLinkVersionMismatch,
			default => null,
		};
		if ($refusalReason !== null)
		{
			return UnifiedLinkAccessLevel::Denied;
		}

		$level = $this->shortLinkOpening->getEffectiveAccessLevel((int)$this->getCurrentUser()?->getId());
		if ($level === null)
		{
			$refusalReason = OpenRefusalReason::LinkAccessUnavailable;
		}

		return $level ?? UnifiedLinkAccessLevel::Denied;
	}

	private function getUnifiedLinkAccessService(): UnifiedLinkAccessService
	{
		return ServiceLocator::getInstance()->get(UnifiedLinkAccessService::class);
	}

	/**
	 * Shared open flow behind both config channels ({@see self::getEditorConfigAction()} and
	 * {@see self::getEditorConfigForExternalLinkAction()}): the file guard, the fresh-open vs.
	 * version-stream decision, the open retry cycle with the downgrade after it and the restriction
	 * payload. It runs on an already-authorized session, so authorization (a `CurrentUser` re-check
	 * vs. an ExternalLink check) and the pre-open edit->view downgrade stay in the callers; the
	 * open-body itself is built from whichever identity the session carries
	 * ({@see self::buildOpenBody()} branches on the session's external link, never forcing
	 * a `CurrentUser`).
	 */
	private function buildEditorConfig(
		DocumentSession $documentSession,
		bool $canDownload,
		?int $authorizedExternalLinkId = null,
	): ?array
	{
		$this->resetCapacityFallback();
		$this->openedDocumentSession = null;

		// Engine isolation: this shared choke-point may be reached without the SERVICE auto-wire
		// filter (the component path resolves a DocumentSession by id and calls the action directly).
		// Refuse any non-vibeoffice session so the owner of an OnlyOffice session cannot open their
		// own file on vibeoffice ("one document — one engine"), which would leak vo-metadata into a
		// foreign context and spawn phantom versions.
		if ($documentSession->getService() !== Models\DocumentService::Vibeoffice)
		{
			$this->recordOpenRefusal(OpenRefusalReason::SessionServiceMismatch);

			return $this->showNotFoundConfig();
		}

		$file = $documentSession->getFile();
		if (!$file)
		{
			$this->recordOpenRefusal(OpenRefusalReason::FileMissing);
			$this->addError(new Error('Could not find the file (content).'));

			return null;
		}
		$selection = OpenRoutePolicy::selectSession($documentSession);
		if ($selection === null)
		{
			$this->recordOpenRefusal(OpenRefusalReason::ContentUnavailable);

			return $this->showNotFoundConfig();
		}

		if ($documentSession->isEdit() && !$selection['editable'])
		{
			$documentSession = $this->findViewSession($documentSession);
			if (!$documentSession)
			{
				$this->recordOpenRefusal(OpenRefusalReason::ViewSessionUnavailable);

				return null;
			}
		}

		if ($this->openObservationScope !== null)
		{
			$this->openObservationScope->documentSession = $documentSession;
		}

		if ($this->isSelectedContentTooLarge($documentSession, $file))
		{
			$this->recordOpenRefusal(OpenRefusalReason::FileTooLarge);
			$this->addError(new Error(
				'The document exceeds the file size limit.',
				OpenFailureCode::FileTooLarge->value,
				['responseVerified' => false, 'requestSent' => false, 'preflight' => true],
			));

			return null;
		}

		// The document source (`document.url`/`document.filetype`) is always sent: for a
		// version-bound session it points at that version's content, and on a join of a
		// live session the platform ignores `document.url` anyway, so the current-file
		// behaviour is unchanged.
		$withDocumentSource = true;

		// An HTTP hit opens once and never sleeps: a temporary refusal becomes the "saving" screen, whose
		// client repeats the open after Retry-After.
		$openResult = $this->openDocumentSession(
			documentSession: $documentSession,
			file: $file,
			withDocumentSource: $withDocumentSource,
			canDownload: $canDownload,
			policy: OpenRetryPolicy::singleAttempt(),
		);
		if (!$openResult->isSuccess() && SessionRegistry::isReplaceableExpiredOpen($openResult))
		{
			$replacement = $this->replaceExpiredOpenSession($documentSession);
			if ($replacement !== null)
			{
				if ($this->openObservationScope !== null)
				{
					$this->openObservationScope->documentSession = $replacement;
					$this->openObservationScope->replacedSessionId = (int)$documentSession->getId();
					$this->openObservationScope->openRefusal = [];
				}
				$documentSession = $replacement;
				$openResult = $this->openDocumentSession(
					documentSession: $documentSession,
					file: $file,
					withDocumentSource: $withDocumentSource,
					canDownload: $canDownload,
					policy: OpenRetryPolicy::singleAttempt(),
				);
			}
		}
		if (!$openResult->isSuccess())
		{
			if ($documentSession->isEdit() && $this->isVerifiedCapacityFailure($this->originalOpenFailure))
			{
				return $this->buildCapacityFallbackConfig(
					$documentSession, $file, $canDownload, $authorizedExternalLinkId,
				);
			}
			if ($documentSession->isEdit() && $this->shouldDowngradeToView($openResult))
			{
				$this->startOpenViewFallback($documentSession, 'doc_full');
				$documentSession = $this->findViewSession($documentSession, matchEditorMode: true);
				if (!$documentSession)
				{
					return null;
				}

				// A separate VIEW opens once as well.
				$openResult = $this->openDocumentSession(
					documentSession: $documentSession,
					file: $file,
					withDocumentSource: $withDocumentSource,
					canDownload: $canDownload,
					policy: OpenRetryPolicy::singleAttempt(),
				);
			}

			if (!$openResult->isSuccess())
			{
				$this->addOpenErrors($openResult->getErrors());

				return null;
			}
		}

		$editorConfig = $openResult->getData()['editorConfig'] ?? null;
		if (!$editorConfig instanceof EditorConfigResponse)
		{
			return null;
		}

		$this->openedDocumentSession = $documentSession;

		return $editorConfig->toArray() + [
			'openingBudget' => $this->openingBudget?->toArray(),
		];
	}

	private function isVerifiedCapacityFailure(?Result $result): bool
	{
		if ($result === null || $result->isSuccess())
		{
			return false;
		}
		foreach ($result->getErrors() as $error)
		{
			$data = $error->getCustomData();
			if ($this->normalizeHttpStatus($error->getCode()) === 503 && is_array($data)
				&& ($data['responseVerified'] ?? null) === true
				&& $this->normalizeHttpStatus($data['httpStatus'] ?? null) === 503
				&& ($data['platformCode'] ?? null) === 'no_capacity')
			{
				return true;
			}
		}

		return false;
	}

	private function buildCapacityFallbackConfig(
		DocumentSession $source,
		Disk\File $file,
		bool $canDownload,
		?int $authorizedExternalLinkId = null,
	): ?array
	{
		$this->startOpenViewFallback($source, 'no_capacity');
		$this->capacitySourceFailure = $this->originalOpenFailure;
		$sourceEdit = Document\Vibeoffice\DocumentSessionManager::snapshotSession($source);
		$outcome = $this->capacityFallbackOutcome = (new Result())->setData([
			'reason' => 'capacity', 'sourceEdit' => $sourceEdit, 'attemptedType' => DocumentSession::TYPE_VIEW,
			'view' => null, 'selection' => 'none', 'ownedRows' => [], 'ownedOpenResources' => [],
			'cleanup' => new Result(),
		]);
		$viewPrepared = false;
		try
		{
			$view = $this->findViewSession($source, true);
			if ($view === null)
			{
				$data = $outcome->getData();
				$outcome->setData(array_replace($data, [
					'view' => null,
					'selection' => $data['selection'] === 'new' ? 'partial' : $data['selection'],
				]));
				if ($outcome->isSuccess())
				{
					$outcome->addError(new Error('Could not prepare the Vibeoffice view.', 'vibeoffice_view_failed'));
				}

				return null;
			}
			$outcome->setData(array_replace($outcome->getData(), ['view' => $view]));
			$viewFile = $view->getFile();
			if (!$viewFile || !$view->isView() || OpenRoutePolicy::selectSession($view) === null)
			{
				$this->recordOpenRefusal(
					$viewFile ? OpenRefusalReason::ContentUnavailable : OpenRefusalReason::FileMissing,
				);
				$outcome->addError(new Error('Could not select the Vibeoffice view.', 'not_found'));

				return null;
			}
			$viewPrepared = true;
			$open = $this->openDocumentSession(
				$view, $viewFile, true, $canDownload, OpenRetryPolicy::singleAttempt(), restartClosedOnce: false,
			);
			if (!$open->isSuccess())
			{
				$outcome->addErrors($open->getErrors());

				return null;
			}
			$config = $open->getData()['editorConfig'] ?? null;
			if (!$config instanceof EditorConfigResponse)
			{
				$outcome->addError(new Error('Could not read the Vibeoffice view configuration.', 'vibeoffice_view_failed'));

				return null;
			}
			$this->openedDocumentSession = $view;

			return $config->toArray() + ['openingBudget' => $this->openingBudget?->toArray()];
		}
		catch (\Throwable)
		{
			if (!$viewPrepared)
			{
				$this->recordOpenRefusal(OpenRefusalReason::ViewSessionUnavailable);
				$data = $outcome->getData();
				$outcome->setData(array_replace($data, [
					'view' => null, 'selection' => $data['selection'] === 'new' ? 'partial' : $data['selection'],
				]));
			}
			$outcome->addError(new Error('Could not prepare the Vibeoffice view.', 'vibeoffice_view_failed'));

			return null;
		}
		finally
		{
			$cleanup = $this->releaseCapacityFallbackAttempts($sourceEdit, $outcome, $authorizedExternalLinkId);
			if ($this->openObservationScope !== null)
			{
				$this->openObservationScope->viewFallback['fallback_cleanup_ok'] = $cleanup->isSuccess();
			}
			$outcome->setData(array_replace($outcome->getData(), [
				'ownedOpenResources' => $this->registeredOpenAttempts,
				'cleanup' => $cleanup,
			]));
			if (!$outcome->isSuccess())
			{
				$this->addOpenErrors($outcome->getErrors());
			}
		}
	}

	private function releaseCapacityFallbackAttempts(
		array $sourceEdit,
		Result $outcome,
		?int $authorizedExternalLinkId = null,
	): Result
	{
		$currentUserId = (int)User::resolveUserId($this->getCurrentUser());
		$canReleaseSource = $authorizedExternalLinkId !== null
			? $authorizedExternalLinkId > 0 && $sourceEdit['externalLinkId'] === $authorizedExternalLinkId
			: $currentUserId > 0 && $sourceEdit['userId'] === $currentUserId;
		$candidates = [[$sourceEdit, 'EDIT']];
		if (!$outcome->isSuccess())
		{
			foreach ($outcome->getData()['ownedRows'] as $row)
			{
				$candidates[] = [$row, 'VIEW'];
			}
		}
		$cleanup = new Result();
		$statuses = [];
		$finalizer = new TerminalSessionFinalizer();
		foreach ($candidates as [$snapshot, $kind])
		{
			$tokens = [];
			foreach ($this->registeredOpenAttempts as $resource)
			{
				if ($resource['sessionId'] === $snapshot['sessionId'])
				{
					$tokens[] = $resource['openToken'];
				}
			}
			foreach ($tokens ?: [null] as $token)
			{
				$result = $finalizer->releaseRefusedCapacityAttempt($snapshot + [
					'kind' => $kind, 'selection' => $kind === 'VIEW' ? 'new' : 'reused',
					'refused' => true, 'openToken' => $token,
					'preserveLocalSession' => $kind === 'EDIT' && !$canReleaseSource,
				]);
				$statuses[] = $result->getData();
				$cleanup->addErrors($result->getErrors());
			}
		}

		return $cleanup->setData(['attempts' => $statuses]);
	}

	private function isSelectedContentTooLarge(DocumentSession $documentSession, Disk\File $file): bool
	{
		$limit = $this->getConfiguration()->getMaxFileSize();
		if ($limit <= 0)
		{
			return false;
		}

		$version = $documentSession->getVersionId() > 0 ? $documentSession->getVersion() : null;
		$selectedSize = $version ? (int)$version->getSize() : (int)$file->getSize();

		return $selectedSize > $limit;
	}

	private function findViewSession(
		DocumentSession $documentSession,
		bool $capacityFallback = false,
		bool $matchEditorMode = false,
	): ?DocumentSession
	{
		if ($documentSession->getService() !== Models\DocumentService::Vibeoffice)
		{
			$this->recordOpenRefusal(OpenRefusalReason::ViewSessionUnavailable);
			$this->showNotFoundConfig();

			return null;
		}

		$context = $documentSession->getContext();
		$file = $documentSession->getFile();
		if (!$context || !$file)
		{
			$this->recordOpenRefusal(OpenRefusalReason::ViewSessionUnavailable);
			$this->showNotFoundConfig();

			return null;
		}

		$manager = $this->getSessionManager();
		$manager
			->setSessionType(DocumentSession::TYPE_VIEW)
			->setUserId($context->getExternalLink() instanceof ExternalLink
				? $documentSession->getUserId()
				: (int)$this->getCurrentUser()->getId(),
			)
			->setFile($file)
			->setVersion($documentSession->getVersion())
			->setAttachedObject($context->getAttachedObject())
			->setSessionContext($context)
		;
		$editorModeKey = Document\Vibeoffice\DocumentSessionManager::CONTEXT_VO_EDITOR_MODE_KEY;
		$editorMode = Document\Vibeoffice\DocumentSessionManager::extractVoMetadata($documentSession)[$editorModeKey] ?? null;
		$requiredEditorMode = is_int($editorMode) ? $editorMode : Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL;
		if ($capacityFallback)
		{
			$selection = $manager->findOrCreateSessionWithOwnership(true);
			$data = $selection->getData();
			$viewSession = $data['session'];
			if ($viewSession !== null && $data['selection'] === 'reused'
				&& !$this->hasCompatibleCapacityViewContext($documentSession, $viewSession))
			{
				// A lookup may find a live VIEW opened through another attachment. Create our
				// requested context without changing that row; addSession pins its INSERT atomically.
				$viewSession = $manager->addSession();
				$data = [
					'session' => $viewSession,
					'selection' => $viewSession === null ? 'none' : 'new',
					'ownedRows' => $viewSession === null
						? [] : [Document\Vibeoffice\DocumentSessionManager::snapshotSession($viewSession)],
				];
				if ($viewSession === null)
				{
					$this->capacityFallbackOutcome->addErrors($manager->getErrors());
				}
			}
			// Keep the receipt before metadata persistence or a reload can lose the object.
			$this->capacityFallbackOutcome->setData(array_replace($this->capacityFallbackOutcome->getData(), [
				'view' => $viewSession,
				'selection' => $data['selection'],
				'ownedRows' => $data['ownedRows'],
			]));
			if (!$selection->isSuccess())
			{
				$this->capacityFallbackOutcome->addErrors($selection->getErrors());
			}
		}
		else
		{
			$viewSession = $manager->findOrCreateSession(
				true,
				viewEditorMode: $matchEditorMode ? $requiredEditorMode : null,
			);
		}
		if (!$viewSession)
		{
			$this->recordOpenRefusal(OpenRefusalReason::ViewSessionUnavailable);
			if (!$capacityFallback)
			{
				$this->addErrors($manager->getErrors());
			}

			return null;
		}

		$this->observeOpenFallbackView($viewSession);
		if ($editorMode !== null)
		{
			if (!$manager->persistSessionMetadata($viewSession, [$editorModeKey => $editorMode]))
			{
				$this->recordOpenRefusal(OpenRefusalReason::ViewModePersistFailed);
				$error = new Error('Could not persist the Vibeoffice view mode.', SessionRegistry::ERROR_CODE_BUSY);
				if ($capacityFallback)
				{
					$this->capacityFallbackOutcome->addError($error);
				}
				else
				{
					$this->addOpenErrors([$error]);
				}

				return null;
			}

			$viewSession = DocumentSession::loadById($viewSession->getId());
			if ($viewSession === null)
			{
				$this->recordOpenRefusal(OpenRefusalReason::ViewSessionReloadFailed);
			}
		}

		return $viewSession;
	}

	private function hasCompatibleCapacityViewContext(DocumentSession $source, DocumentSession $view): bool
	{
		$sourceContext = $source->getContext();
		$viewContext = $view->getContext();
		$modeKey = Document\Vibeoffice\DocumentSessionManager::CONTEXT_VO_EDITOR_MODE_KEY;
		$usual = Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL;

		return $sourceContext !== null && $viewContext !== null
			&& $sourceContext->getObjectId() === $viewContext->getObjectId()
			&& $sourceContext->getAttachedObjectId() === $viewContext->getAttachedObjectId()
			&& $sourceContext->getExternalLinkId() === $viewContext->getExternalLinkId()
			&& (Document\Vibeoffice\DocumentSessionManager::extractVoMetadata($source)[$modeKey] ?? $usual)
				=== (Document\Vibeoffice\DocumentSessionManager::extractVoMetadata($view)[$modeKey] ?? $usual);
	}

	/**
	 * ALG-EXTERNAL-GRANT authorization: an external session may be accessed only while the
	 * ExternalLink is valid — not expired, and (if password-protected) with the password already
	 * validated within the external-link session.
	 * The session hash stays the second factor via the auto-wire. Rights of any current user are
	 * deliberately ignored here — the source of truth is the link (access is never wider than it).
	 */
	private function canAccessExternalSession(
		DocumentSession $documentSession,
		ExternalLink $link,
		?OpenRefusalReason &$refusalReason = null,
	): bool
	{
		$file = $documentSession->getFile();
		$externalLinkObject = $link->getObject();
		if (!$file || $file->isDeleted())
		{
			$refusalReason = OpenRefusalReason::FileMissing;

			return false;
		}
		if (!$externalLinkObject || $externalLinkObject->isDeleted())
		{
			$refusalReason = OpenRefusalReason::LinkAccessUnavailable;

			return false;
		}

		if (!$this->isFileCoveredByExternalLink($file, $externalLinkObject))
		{
			$refusalReason = OpenRefusalReason::LinkAccessUnavailable;

			return false;
		}

		if (!$this->canOpenExternalLinkByPortalPolicy($link))
		{
			$refusalReason = OpenRefusalReason::LinkAccessUnavailable;

			return false;
		}

		if ($link->isExpired())
		{
			$refusalReason = OpenRefusalReason::LinkAccessUnavailable;

			return false;
		}

		if ($link->hasPassword() && !$this->isExternalLinkPasswordValidated($link))
		{
			$refusalReason = OpenRefusalReason::LinkPasswordUnconfirmed;

			return false;
		}

		return true;
	}

	private function isFileCoveredByExternalLink(Disk\File $file, Disk\BaseObject $externalLinkObject): bool
	{
		$fileId = (int)$file->getRealObjectId();
		$externalLinkObjectId = (int)$externalLinkObject->getRealObjectId();
		if ($fileId === $externalLinkObjectId)
		{
			return true;
		}

		if (!$externalLinkObject instanceof Folder)
		{
			return false;
		}

		return (bool)ObjectPathTable::query()
			->setSelect(['ID'])
			->where('OBJECT_ID', $fileId)
			->where('PARENT_ID', $externalLinkObjectId)
			->setLimit(1)
			->fetch()
		;
	}

	private function canDownloadByCurrentUser(DocumentSession $documentSession): bool
	{
		return $this->canDownloadBySecurityContext($documentSession);
	}

	private function canReadFileByCurrentUser(DocumentSession $documentSession): bool
	{
		$file = $documentSession->getFile();
		$storage = $file?->getStorage();
		if (!$file || !$storage)
		{
			return false;
		}

		return $file->canRead($storage->getCurrentUserSecurityContext());
	}

	private function canDownloadByExternalLink(
		DocumentSession $documentSession,
		ExternalLink $externalLink,
	): bool
	{
		if ($externalLink->allowEdit())
		{
			return true;
		}

		$file = $documentSession->getFile();
		if (!$file)
		{
			return false;
		}

		return ServiceLocator::getInstance()
			->get(DownloadAccess::class)
			->checkExternalLink($file, $externalLink)
		;
	}

	private function canDownloadByUnifiedLink(
		DocumentSession $documentSession,
		UnifiedLinkAccessLevel $accessLevel,
	): bool
	{
		if ($accessLevel->canEdit())
		{
			return true;
		}

		return $this->canDownloadBySecurityContext($documentSession, true);
	}

	private function canDownloadBySecurityContext(
		DocumentSession $documentSession,
		bool $useExternalContext = false,
	): bool
	{
		$file = $documentSession->getFile();
		$storage = $file?->getStorage();
		if (!$file || !$storage)
		{
			return false;
		}

		$securityContext = $storage->getCurrentUserSecurityContext($useExternalContext);

		return $file->canDownload($securityContext);
	}

	/**
	 * The portal policy of opening the link (ALG-02): the same decision the public external-link
	 * page makes, so both entry points answer identically for every kind of link.
	 */
	private function canOpenExternalLinkByPortalPolicy(ExternalLink $link): bool
	{
		return ServiceLocator::getInstance()
			->get(ExternalLinkOpenPolicy::class)
			->canOpenByPortalPolicy($link)
		;
	}

	/**
	 * Whether the ExternalLink password was already validated within the current external-link session.
	 */
	private function isExternalLinkPasswordValidated(ExternalLink $link): bool
	{
		return ServiceLocator::getInstance()
			->get(ExternalLinkPasswordService::class)
			->isConfirmed($link)
		;
	}

	/**
	 * Re-validates that the current user may access the session's file before
	 * re-issuing the editor config. Relies on the session model's own double rights
	 * check (File + AttachedObject through the session context), identical in spirit
	 * to the load* actions.
	 */
	private function canAccessSession(
		DocumentSession $documentSession,
		?OpenRefusalReason &$refusalReason = null,
		array &$checks = [],
	): bool
	{
		$currentUser = $this->getCurrentUser();
		if (!$currentUser)
		{
			return false;
		}

		$hasFile = null;
		$allowed = $documentSession->checkUserModeAccess($currentUser, $hasFile);
		if ($hasFile === false)
		{
			$refusalReason = OpenRefusalReason::FileMissing;
		}
		elseif ($allowed === false)
		{
			$isEdit = $documentSession->isEdit();
			$refusalReason = $isEdit ? OpenRefusalReason::EditDenied : OpenRefusalReason::ReadDenied;
			$checks = [$isEdit ? 'session_can_edit' : 'session_can_read' => false];
		}

		return $allowed === true;
	}

	private function showNotFoundConfig(): ?array
	{
		$this->addError(new Error('Could not find the document session.', 'not_found'));

		return null;
	}

	/**
	 * P3.T2: builds the open body, performs the server-to-server
	 * `POST /v1/documents/{docKey}/open` and registers `session_id`/`editor_key`/`rev`. The signed
	 * `config` is returned verbatim to the browser via {@see EditorConfigResponse} and
	 * is NOT rebuilt by the host.
	 *
	 * @param bool $withDocumentSource whether to send `document.url`/`document.filetype`.
	 *        On a join of a live session (joined:true) the platform ignores them.
	 * @param OpenRetryPolicy|null $policy the retry policy of the cycle; null resolves the one of the
	 *        portal configuration. {@see OpenRetryPolicy::singleAttempt()} for an open that must not
	 *        be repeated.
	 */
	protected function openDocumentSession(
		DocumentSession $documentSession,
		Disk\File $file,
		bool $withDocumentSource,
		bool $canDownload = true,
		?OpenRetryPolicy $policy = null,
		bool $restartClosedOnce = true,
	): Result
	{
		$this->originalOpenFailure = null;
		try
		{
			$client = $this->getProtocolClient();
			// buildOpenBody signs the egress URL; with an empty api-secret signing
			// throws (defense-in-depth, alongside EgressUrlSignatureCheck denial).
			// The body is assembled once and reused by every attempt of the cycle: the signed egress
			// URL outlives the budget, and an open without a document source is refused by the
			// platform with `409 session_closing`.
			$body = $this->buildOpenBody($documentSession, $file, $withDocumentSource, $canDownload);
		}
		catch (\Throwable $e)
		{
			$this->recordOpenRefusal(OpenRefusalReason::RequestBuildFailed);

			return (new Result())->addError(new Error($e->getMessage()));
		}

		return $this->openRegisteredDocumentSession(
			$documentSession, $client, $body, $policy, validateFresh: true, restartClosedOnce: $restartClosedOnce,
		);
	}

	/**
	 * The clock and the delay are parameters for the same reason the cycle of `open` has them: a case
	 * states the time it means instead of waiting for it.
	 */
	protected function openRegisteredDocumentSession(
		DocumentSession $documentSession,
		ProtocolClientInterface $client,
		array $body,
		?OpenRetryPolicy $policy = null,
		?SessionRegistry $registry = null,
		?callable $clock = null,
		?callable $lockSleeper = null,
		bool $validateFresh = false,
		bool $restartClosedOnce = true,
		?string $reopenOwner = null,
		bool $recoverStale = true,
		?string $confirmedClosedToken = null,
	): Result
	{
		if ($this->openObservationScope !== null
			&& ($this->openObservationScope->openRefusal['failure_stage'] ?? null)
				=== OpenRefusalReason::RESPONSE_FINALIZATION_STAGE)
		{
			$this->openObservationScope->openRefusal = [];
		}
		$registry ??= new SessionRegistry(
			clientOriginProvider: new ConfiguredClientOriginProvider($this->getConfiguration()),
		);
		$policy ??= OpenRetryPolicy::createFromConfiguration($this->getConfiguration());
		$clock ??= static fn(): float => hrtime(true) / 1e9;
		$lockSleeper ??= static function (int $microseconds): void
		{
			usleep($microseconds);
		};

		$deadline = $clock() + $policy->getBudgetSeconds();
		if ($this->openingBudget !== null)
		{
			if ($this->openingBudget->remainingMs() === 0)
			{
				$this->recordOpenRefusal(OpenRefusalReason::DeadlineExceeded);

				return (new Result())->addError(new Error('Opening deadline exceeded.', 'vibeoffice_open_deadline'));
			}
			$deadline = min($deadline, $this->openingBudget->deadlineForOpen());
		}
		$hostDocKey = HostDocumentKey::resolve($documentSession);
		$persistedState = (new Document\Vibeoffice\DocumentStateRepository())->getByKey($hostDocKey);
		$scopeVersion = Document\Vibeoffice\SharedSessionScope::version($persistedState);
		if (!in_array($scopeVersion, [0, 1], true))
		{
			return (new Result())->addError(new Error('Unknown editing scope version.', SessionRegistry::ERROR_CODE_FAILED));
		}
		$recoveryBinding = null;
		if ($scopeVersion !== 1)
		{
			$freshRecoverySession = DocumentSession::loadById((int)$documentSession->getId()) ?? $documentSession;
			$recoveryVo = Document\Vibeoffice\DocumentSessionManager::extractVoMetadata($freshRecoverySession);
			$hasOpenDebt = OpenAttemptState::protectsCarrier($recoveryVo);
			$statusDeadline = $policy->getBudgetSeconds() > 0 ? $deadline : $this->openingBudget?->deadlineForOpen();
			$bindingResult = (new Document\Vibeoffice\OpenRecoveryBinding($this->getConfiguration()))
				->load($client, $hasOpenDebt, $statusDeadline);
			if (!$bindingResult->isSuccess())
			{
				return $bindingResult;
			}
			$recoveryBinding = ($bindingResult->getData()['available'] ?? false) ? $bindingResult->getData() : null;
		}
		$shortLinkId = null;
		$freshSharedDocument = null;
		if ($scopeVersion === 1)
		{
			if ($confirmedClosedToken !== null)
			{
				return (new Result())->addError(new Error('Editing scope changed.', OpenFailureCode::InProgress->value));
			}
			if ($validateFresh && $this->canRecoverOriginal && (int)$persistedState['EDIT_FENCE_STATE'] === 2)
			{
				$recovery = $this->recoverStuckOriginal($documentSession, $client);
				if ($recovery !== null)
				{
					return $recovery;
				}
			}
			$freshSharedDocument = is_array($body['document'] ?? null) ? $body['document'] : null;
			$beginResult = $registry->prepareSharedOpen($documentSession, $body);
			$restartClosedOnce = false;
		}
		else
		{
			$shortLinkId = $documentSession->isEdit() && $this->shortLinkOpening !== null
				? (int)$this->shortLinkOpening->getExternalLink()->getId()
				: null
			;
			$beginResult = $this->beginOpenWithRetries(
				$registry,
				$documentSession,
				$hostDocKey,
				$policy,
				$clock,
				$lockSleeper,
				$deadline,
				$reopenOwner,
				$this->resolveOpenParticipant($body, $shortLinkId),
				$shortLinkId,
				$confirmedClosedToken,
			);
		}
		if (!$beginResult->isSuccess())
		{
			if ($recoverStale && $recoveryBinding !== null && $this->isRecoverableOpenFailure($beginResult))
			{
				return $this->observeOpenRecoveryResult($this->recoverRegisteredOpen(
					$documentSession, $client, $body, $registry, $recoveryBinding, null,
					$shortLinkId, $policy, $clock, $lockSleeper,
				));
			}
			if ($this->isLocalOpenSealRefusal($beginResult))
			{
				return $this->observeOpenRecoveryResult($beginResult);
			}
			$this->recordOpenRegistryRefusal(OpenRefusalReason::RegistrationFailed, $beginResult, $registry);

			return $beginResult;
		}

		$reservation = $beginResult->getData();
		if ($this->openObservationScope !== null && isset($reservation['closedRecoveryOutstanding']))
		{
			$this->openObservationScope->closedRecoveryOutstanding = $reservation['closedRecoveryOutstanding'];
		}
		$openToken = $reservation['openToken'];
		$addressedCloseReplay = ($reservation['addressedCloseReplay'] ?? false) === true;
		$this->registeredOpenAttempts[] = Document\Vibeoffice\DocumentSessionManager::snapshotSession($documentSession)
			+ ['openToken' => $openToken];
		$currentBody = $reservation['body'] ?? $body;
		$body = $reservation['replayBody'] ?? $currentBody;
		if ($addressedCloseReplay && array_key_exists('url', $body['document'] ?? []))
		{
			$body['document']['url'] = $this->resignReplayedSourceUrl($documentSession, $body, $currentBody);
		}
		$replayBody = null;
		if ($scopeVersion === 0 && $shortLinkId === null && !(int)$documentSession->getExternalLinkId())
		{
			$replayBody = $body;
			if (array_key_exists('url', $replayBody['document'] ?? []))
			{
				// The source signature is generated anew. Keep its place for the original fingerprint.
				$replayBody['document']['url'] = null;
			}
		}
		$body['host_open_id'] = $openToken;
		// The origin is the snapshot of the reservation; a body reused by a reopen must not keep the old one.
		unset($body['client']['origin']);
		if (($body['client'] ?? null) === [])
		{
			unset($body['client']);
		}
		$clientOrigin = $reservation['clientOrigin'] ?? null;
		if (is_string($clientOrigin))
		{
			$body['client']['origin'] = $clientOrigin;
		}
		$fingerprint = $this->fingerprintOpen($client, $documentSession, $hostDocKey, $body);
		if ($fingerprint === null)
		{
			$this->recordOpenRefusal(OpenRefusalReason::RequestBindingFailed);

			return (new Result())->addError(new Error(
				'Vibeoffice open request cannot be bound to its token unambiguously.',
				SessionRegistry::ERROR_CODE_OPEN_UNRESOLVED,
			));
		}
		// A send of an attempt started before document.source_version is bound to the request without it.
		$sourcelessBody = $this->withoutSourceVersion($documentSession, $body);
		$sourcelessFingerprint = $sourcelessBody === null
			? null
			: $this->fingerprintOpen($client, $documentSession, $hostDocKey, $sourcelessBody)
		;
		$trustedTransport = !$client instanceof ProtocolClient || $client->isTrustedTransport();
		$right = null;
		$finalization = null;
		$unsupportedRefusal = false;
		$sealedRefusal = null;
		$canMarkOpenSealed = $scopeVersion === 0 && $documentSession->isView() && $trustedTransport;
		$admit = function () use ($registry, $openToken, $fingerprint, $recoveryBinding, $body, $replayBody,
			$sourcelessBody, $sourcelessFingerprint, $client, $documentSession, $hostDocKey, &$right): Result {
			if ($recoveryBinding === null)
			{
				$admission = $registry->admitOpenSend($openToken, $fingerprint, $replayBody, $sourcelessFingerprint);
				if ($admission->isSuccess() && ($admission->getData()['sourceVersionDropped'] ?? false) === true)
				{
					$admission->setData($admission->getData() + ['body' => $sourcelessBody]);
				}
			}
			else
			{
				$admission = $registry->admitOpenSendWithRecovery($openToken, $recoveryBinding, $body,
					function (array &$request, ?array $recovery) use ($client, $documentSession, $hostDocKey): ?string {
						if (($recovery['originProtocol'] ?? null) === 1 && !$documentSession->isVersion()
							&& isset($request['document']['url']))
						{
							$request['document']['url'] = $this->resignRecoveredSourceUrl(
								$documentSession,
								$request,
								$recovery,
							);
						}

						return $this->fingerprintOpen($client, $documentSession, $hostDocKey, $request);
					}, $replayBody,
					fn(array $request): ?array => $this->withoutSourceVersion($documentSession, $request),
				);
			}
			$right = $admission->isSuccess() ? $admission->getData()['right'] : null;
			if (!$admission->isSuccess())
			{
				$this->recordOpenRegistryRefusal(OpenRefusalReason::SendAdmissionFailed, $admission, $registry);
			}

			return $admission;
		};
		$settle = function (Result $sendResult) use (
			$registry,
			$hostDocKey,
			$trustedTransport,
			$canMarkOpenSealed,
			&$right,
			&$finalization,
			&$unsupportedRefusal,
			&$sealedRefusal,
		): ?array {
			$sendRight = $right;
			$right = null;
			if ($canMarkOpenSealed && $sendRight !== null && $this->isVerifiedOpenSeal($sendResult))
			{
				$sealedRefusal = $registry->markOpenSealed($sendRight);
				return null;
			}
			$unsupportedRefusal = $trustedTransport && $this->isUnsupportedOpenRecovery($sendResult);
			$finalization = $this->settleFailedSend(
				$registry, $hostDocKey, $sendRight, $sendResult, $trustedTransport,
			) ?? $finalization;

			return $finalization;
		};
		try
		{
			$openResult = $this->openDocumentSessionWithRetries(
				$documentSession,
				$client,
				$body,
				$policy,
				$clock,
				deadline: $deadline,
				validateFresh: $validateFresh || $addressedCloseReplay,
				admitSend: $admit,
				settleSend: $settle,
				freshSharedDocument: $freshSharedDocument,
			);
			$this->recordUnsupportedOpenRecovery($openResult);
			if ($openResult->isSuccess())
			{
				$sendRight = $right;
				$right = null;
				$openResult = $this->completeOpenedSession(
					$documentSession,
					$registry,
					$openToken,
					$openResult,
					sendRight: $sendRight,
					trustedTransport: $trustedTransport,
				);
				$finalization = $openResult->getData()['finalization'] ?? $finalization;
				if ($openResult->isSuccess() || ($openResult->getData()['terminal'] ?? false))
				{
					return $openResult;
				}
			}
		}
		catch (\Throwable)
		{
			if (($openResult ?? null)?->isSuccess())
			{
				$this->recordOpenRefusal(OpenRefusalReason::OpenCompletionFailed);
			}

			$openResult = (new Result())->addError(new Error(
				'Vibeoffice transport failed before a verified response.',
				'vibeoffice_transport_unknown',
				['responseVerified' => false],
			));
		}
		if ($sealedRefusal !== null)
		{
			$openResult = $sealedRefusal;
		}
		if (($finalization['legacyTerminal'] ?? false) === true)
		{
			$openResult = (new Result())->addError(new Error(
				'The Vibeoffice session was closed while opening.', 'vibeoffice_session_closed',
			));
			$this->openFinalizations ??= new \WeakMap();
			$this->openFinalizations[$openResult] = $finalization;

			return $this->cancelRegisteredOpen($registry, $openToken, $hostDocKey, $openResult, $documentSession);
		}

		if ($unsupportedRefusal)
		{
			return $this->cancelRegisteredOpen(
				$registry, $openToken, $hostDocKey, $openResult, $documentSession, definitiveRefusal: true, discardAttempt: true,
			);
		}

		if ($restartClosedOnce && ($finalization['addressedCloseConfirmed'] ?? false))
		{
			$access = $this->validateFreshOpenSession($documentSession);
			if (!$access->isSuccess())
			{
				return $access;
			}
			$fresh = DocumentSession::loadById($documentSession->getId());
			$file = $fresh?->getFile();
			if (!$fresh || !$file)
			{
				return (new Result())->addError(new Error('Vibeoffice session is unavailable.', 'open_identity_mismatch'));
			}
			$storage = $file->getStorage();
			if (!$storage)
			{
				return (new Result())->addError(new Error('Vibeoffice access was revoked.', 'open_access_revoked'));
			}
			if ($this->unifiedLinkAccessLevel !== null)
			{
				$this->unifiedLinkAccessLevel = $this->resolveConfigAccessLevel($fresh);
			}
			$level = $this->unifiedLinkAccessLevel;
			$security = $storage->getProxyType()->getSecurityContextByUser($this->getCurrentUser()?->getId());
			if ($security instanceof Disk\Security\DiskSecurityContext)
			{
				$security->checkUnifiedLink($level !== null);
			}
			$allowed = $level === null
				? ($fresh->isEdit() ? $fresh->canEdit($security) : $fresh->canRead($security))
				: ($fresh->isEdit() ? $level->canEdit() : $level->canRead());
			if (!$allowed)
			{
				return (new Result())->addError(new Error('Vibeoffice access was revoked.', 'open_access_revoked'));
			}
			ServiceLocator::getInstance()->get(DownloadAccess::class)->invalidateObjectOption((int)$file->getRealObjectId());
			$canDownload = ($currentBody['document']['permissions']['download'] ?? true)
				&& ($level?->canEdit() || $file->canDownload($security));
			$freshBody = $this->buildOpenBody($fresh, $file, isset($currentBody['document']['url']), $canDownload);

			return $this->openRegisteredDocumentSession(
				$fresh, $client, $freshBody, $policy, $registry, $clock, $lockSleeper,
				validateFresh: true, restartClosedOnce: false, recoverStale: $recoverStale,
				confirmedClosedToken: $openToken,
			);
		}
		if ($recoverStale && $recoveryBinding !== null && $this->isRecoverableOpenFailure($openResult))
		{
			return $this->observeOpenRecoveryResult($this->recoverRegisteredOpen(
				$documentSession, $client, $body, $registry, $recoveryBinding, $openToken,
				$shortLinkId, $policy, $clock, $lockSleeper,
			));
		}
		if ($sealedRefusal !== null || $this->isLocalOpenSealRefusal($openResult))
		{
			return $this->observeOpenRecoveryResult($openResult);
		}
		if ($finalization !== null)
		{
			$this->openFinalizations ??= new \WeakMap();
			$this->openFinalizations[$openResult] = $finalization;
		}
		if ($restartClosedOnce && $this->hasDefinitiveOpenOutcome($openResult, 409, 'open_session_closed'))
		{
			$cancelled = $this->cancelRegisteredOpen($registry, $openToken, $hostDocKey, $openResult, $documentSession);
			if (($cancelled->getData()['hostDocKey'] ?? null) !== $hostDocKey)
			{
				return $cancelled;
			}
			$fresh = $this->validateFreshOpenSession($documentSession);
			if (!$fresh->isSuccess())
			{
				return $fresh;
			}

			return $this->openRegisteredDocumentSession(
				$documentSession,
				$client,
				$body,
				$policy,
				$registry,
				$clock,
				$lockSleeper,
				validateFresh: true,
				restartClosedOnce: false,
				reopenOwner: $finalization['owner'],
			);
		}

		if ($trustedTransport && ($openResult->getData()['receivedOpenRefusal'] ?? false) === true)
		{
			$refusalResult = $registry->refuseOpen($openToken);
			if (!$refusalResult->isSuccess())
			{
				LoggerProvider::get('disk.vibeoffice.state')->error('vibeoffice state', [
					'operation' => 'refuse_open',
					'code' => 'state_failed',
					'document_session_id' => (int)$documentSession->getId(),
				]);

				return $this->cancelRegisteredOpen(
					$registry, $openToken, $hostDocKey, $openResult, $documentSession, definitiveRefusal: true,
				);
			}

			return $openResult;
		}

		if ($scopeVersion === 1 && $trustedTransport && $validateFresh
			&& $this->sourceChangedDuringPull($documentSession, $openResult))
		{
			$refused = $registry->refuseOpen($openToken);
			if ($refused->isSuccess() && ($refused->getData()['marked'] ?? false) === true)
			{
				// A new admission signs the current source. The request bound to this token stays immutable.
				return (new Result())->addError(new Error(
					'The source changed while opening.', OpenFailureCode::InProgress->value,
					['hostCode' => OpenFailureCode::SOURCE_CHANGED],
				));
			}
		}

		if ($scopeVersion === 1 && $validateFresh && $this->canRecoverOriginal
			&& (($openResult->getData()['stuckOriginalOpen'] ?? false) === true
				|| in_array($registry->getOpenRefusalDiagnostics($openResult)['registry_reason'] ?? null, [
					'token_expired', 'attempt_stopped', 'outstanding_limit_reached',
				], true)))
		{
			$recovery = $this->recoverStuckOriginal($documentSession, $client, $openResult);
			if ($recovery !== null)
			{
				return $recovery;
			}
		}
		if ($scopeVersion === 1 && $trustedTransport && $validateFresh
			&& $client instanceof Document\Vibeoffice\Clients\SaveRecoveryClientInterface)
		{
			$recovery = $this->recoverRefusedSave($documentSession, $client, $openResult, $registry, $openToken);
			if ($recovery !== null)
			{
				return $recovery;
			}
		}
		if ($scopeVersion === 1 && $trustedTransport
			&& ($openResult->getData()['temporaryOpenConflict'] ?? false) === true)
		{
			$abandoned = $registry->abandonSharedOpen($openToken);
			if (!$abandoned->isSuccess())
			{
				return $abandoned;
			}
			$registryId = $abandoned->getData()['registryId'] ?? null;
			$revokeDeadline = $this->openingBudget?->deadlineForOpen() ?? (hrtime(true) / 1e9 + 2);
			if ($registryId !== null && $revokeDeadline > hrtime(true) / 1e9)
			{
				// The mark is already committed. A failed ACK remains due for native maintenance.
				(new Document\Vibeoffice\AccessRevocation(protocolClient: $client))
					->processBinding($registryId, $revokeDeadline);
			}
		}

		return $finalization !== null || $this->isTerminalOpenFailure($openResult)
			? $this->cancelRegisteredOpen($registry, $openToken, $hostDocKey, $openResult, $documentSession)
			: $openResult
		;
	}

	private function sourceChangedDuringPull(DocumentSession $session, Result $openResult): bool
	{
		$sentVersion = $openResult->getData()['sentSourceVersion'] ?? null;
		if (!$session->isEdit() || $session->isVersion() || !is_string($sentVersion)
			|| $this->originalOpenFailure === null || count($this->originalOpenFailure->getErrors()) !== 1)
		{
			return false;
		}

		$answer = $this->originalOpenFailure->getErrors()[0]->getCustomData();
		if (!is_array($answer) || ($answer['responseVerified'] ?? null) !== true
			|| ($answer['httpStatus'] ?? null) !== 502 || ($answer['platformCode'] ?? null) !== 'pull_failed')
		{
			return false;
		}

		$current = $this->fetchMasterSource((int)$session->getObjectId());
		return $current !== null && (int)$current['DELETED_TYPE'] === Disk\Internals\ObjectTable::DELETED_TYPE_NONE
			&& $current['GLOBAL_CONTENT_VERSION'] !== null && (int)$current['FILE_ID'] > 0
			&& !hash_equals(EgressUrlSignatureCheck::sourceVersion(
				(int)$current['FILE_ID'], (int)$current['GLOBAL_CONTENT_VERSION'],
			), $sentVersion);
	}

	private function isStuckOriginalOpen(Result $result): bool
	{
		$errors = $result->getErrors();
		$answer = count($errors) === 1 ? $errors[0]->getCustomData() : null;
		if (!is_array($answer) || ($answer['responseVerified'] ?? null) !== true)
		{
			return false;
		}

		return match ([$answer['httpStatus'] ?? null, $answer['platformCode'] ?? null])
		{
			[410, 'open_operation_sealed'], [410, 'document_key_retired'], [410, 'open_session_expired'],
			[409, 'open_operation_recovery_required'], [409, 'open_session_closed'] => true,
			default => false,
		};
	}

	private function recoverStuckOriginal(
		DocumentSession $session,
		ProtocolClientInterface $client,
		?Result $openFailure = null,
	): ?Result
	{
		if (!$client instanceof Document\Vibeoffice\Clients\RetainedRetirementClientInterface)
		{
			return null;
		}
		try
		{
			return (new Document\Vibeoffice\StuckOriginalRecovery())->tryRecover(
				$session, $client, $this->openingBudget?->deadlineForOpen() ?? hrtime(true) / 1e9 + 3,
				fn(): Result => $this->validateFreshOpenSession($session),
				$openFailure,
			);
		}
		catch (\Throwable)
		{
			return $openFailure;
		}
	}

	private function recoverRefusedSave(
		DocumentSession $session,
		Document\Vibeoffice\Clients\SaveRecoveryClientInterface $client,
		Result $openResult,
		SessionRegistry $registry,
		string $openToken,
	): ?Result
	{
		$error = $this->firstOpenError($openResult->getErrors());
		$raw = $this->originalOpenFailure === null
			? null : $this->firstOpenError($this->originalOpenFailure->getErrors())?->getCustomData();
		if (!is_array($raw) || ($raw['responseVerified'] ?? null) !== true)
		{
			return null;
		}
		$platformAlreadyRetired = ($raw['httpStatus'] ?? null) === 410
			&& ($raw['platformCode'] ?? null) === 'document_key_retired';
		$saveRefused = $error?->getCode() === OpenFailureCode::SaveRefused->value
			&& ($raw['httpStatus'] ?? null) === 409 && ($raw['platformCode'] ?? null) === 'save_refused';
		if ((!$platformAlreadyRetired && !$saveRefused) || !$session->isEdit() || $session->isVersion())
		{
			return null;
		}

		try
		{
			// The answered OPEN never joined a placement. Remove only this attempt from the pending debt.
			$refused = $registry->refuseOpen($openToken);
			if (!$refused->isSuccess() || ($refused->getData()['marked'] ?? false) !== true)
			{
				return null;
			}
			$deadline = $this->openingBudget?->deadlineForOpen() ?? hrtime(true) / 1e9 + 2;

			return (new Document\Vibeoffice\SaveRecovery())->tryRecover(
				$session,
				$client,
				$deadline,
				fn(): Result => $this->validateFreshOpenSession($session),
				platformAlreadyRetired: $platformAlreadyRetired,
				openingDeadline: $this->openingBudget?->deadlineForOpen(),
				allowRetiredKeyWithoutCopy: !$this->originalRecoveryRetry,
			);
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/**
	 * An allow pair ends the attempt only through the finalization this controller made for the Result:
	 * a trusted, correlated answer of its own send, a stop, and no send of the token left outstanding.
	 * The pair itself, or a flag of whoever built the Result, proves nothing.
	 */
	private function hasDefinitiveOpenOutcome(Result $result, int $httpStatus, string $code): bool
	{
		$finalization = $this->findOpenFinalization($result);
		$candidate = match ([$httpStatus, $code])
		{
			[409, 'open_session_closed'] => OpenAttemptState::CANDIDATE_CLOSED,
			[410, 'open_session_expired'] => OpenAttemptState::CANDIDATE_EXPIRED,
			default => null,
		};

		return $finalization !== null
			&& $candidate !== null
			&& $finalization['candidate'] === $candidate
			&& ($candidate !== OpenAttemptState::CANDIDATE_CLOSED || is_string($finalization['owner']))
		;
	}

	private function findOpenFinalization(Result $result): ?array
	{
		$finalization = $this->openFinalizations !== null && isset($this->openFinalizations[$result])
			? $this->openFinalizations[$result]
			: null;

		return is_array($finalization) && ($finalization['finalized'] ?? false) === true ? $finalization : null;
	}

	/**
	 * Settles a send that came back without a config. Only an answer of this very send over a trusted
	 * transport, or the proof that it never left the host, writes its debt off; only an exact allow pair of
	 * such an answer stops the attempt. Returns the finalization when this settlement made it.
	 */
	private function settleFailedSend(
		SessionRegistry $registry,
		string $hostDocKey,
		?OpenSendRight $right,
		Result $sendResult,
		bool $trustedTransport,
	): ?array
	{
		if ($right === null)
		{
			return null;
		}
		$error = $this->firstOpenError($sendResult->getErrors());
		$data = $error?->getCustomData();
		$data = is_array($data) ? $data : [];
		$notSent = ($data['requestSent'] ?? null) === false;
		$gatewayWithoutOutcome = in_array($data['httpStatus'] ?? null, [502, 504], true)
			&& ($data['platformCode'] ?? null) === null;
		$answered = $trustedTransport && ($data['responseVerified'] ?? null) === true && !$gatewayWithoutOutcome;
		$candidate = null;
		if ($answered && $error !== null)
		{
			$candidate = match ($this->splitErrorCode($error))
			{
				[409, 'open_session_closed'] => OpenAttemptState::CANDIDATE_CLOSED,
				[410, 'open_session_expired'] => OpenAttemptState::CANDIDATE_EXPIRED,
				default => null,
			};
		}

		try
		{
			$finalizer = new TerminalSessionFinalizer();
			$settled = $finalizer->withDocumentTransaction(
				$hostDocKey,
				static function () use ($registry, $right, $answered, $notSent, $candidate, $finalizer): Result {
					$settle = $registry->settleOpenSend($right, $answered || $notSent, $candidate,
						finalizeLegacyTerminal: $answered || $notSent);
					if (!$settle->isSuccess())
					{
						return $settle;
					}
					$ids = $settle->getData()['sessionIds'];
					if ($settle->getData()['addressedCloseExpired'] ?? false)
					{
						$ids[] = $right->getDocumentSessionId();
					}
					if ($ids === [])
					{
						return $settle;
					}
					$finalize = $finalizer->finalizeSessions(
						($settle->getData()['legacyTerminal'] ?? false) === true
							? $ids : $registry->getTerminatedSessionIds($ids),
					);

					return $finalize->isSuccess() ? $settle : $finalize;
				},
			);
		}
		catch (\Throwable)
		{
			return null;
		}

		if (!$settled->isSuccess())
		{
			return null;
		}
		$outcome = $settled->getData();
		if ($outcome['addressedCloseConfirmed'] ?? false)
		{
			return $outcome;
		}

		return $outcome['finalized'] ? $outcome : null;
	}

	/**
	 * Fingerprint of the request the token is sent with; the protocol client adds its endpoint, key and
	 * capabilities. Null when the body cannot be bound unambiguously.
	 */
	private function fingerprintOpen(
		ProtocolClientInterface $client,
		DocumentSession $documentSession,
		string $hostDocKey,
		array $body,
	): ?string
	{
		$versionId = $documentSession->getVersionId();
		$sourceBinding = OpenFingerprint::digest([
			(string)$documentSession->getId(),
			(string)$documentSession->getExternalHash(),
			(string)$documentSession->getObjectId(),
			$versionId === null ? 'current-file' : (string)$versionId,
			(string)self::EGRESS_URL_TTL,
		]);
		if ($client instanceof ProtocolClient)
		{
			return $client->fingerprintOpen($hostDocKey, $body, $sourceBinding);
		}

		$rawBody = OpenFingerprint::encodeBody($body);
		$maskedBody = $rawBody === null ? null : OpenFingerprint::maskRawBody($rawBody, $body);

		return $maskedBody === null
			? null
			: OpenFingerprint::digest(['client', $hostDocKey, $sourceBinding, $maskedBody])
		;
	}

	/**
	 * The reservation of the open, asked for again while the named lock of the document is the only
	 * thing in the way: a save running in a neighbouring tab holds that lock for as long as it writes
	 * the version, and letting it fail the open here is exactly the trouble the retry cycle was added
	 * to cure. Every other refusal of the registry is handed back untouched - repeating a UUID already
	 * bound elsewhere buys nothing.
	 *
	 * The repeats live inside the budget of the whole open and cost no request to the platform, so the
	 * cap of ALG-RETRY on the requests of an open stands as it is.
	 */
	private function beginOpenWithRetries(
		SessionRegistry $registry,
		DocumentSession $documentSession,
		string $hostDocKey,
		OpenRetryPolicy $policy,
		callable $clock,
		callable $lockSleeper,
		float $deadline,
		?string $reopenOwner = null,
		?string $participant = null,
		?int $shortLinkId = null,
		?string $confirmedClosedToken = null,
	): Result
	{
		$attempt = 0;
		while (true)
		{
			$attempt++;
			$beginResult = $reopenOwner === null
				? $registry->beginOrResumeOpen(
					$documentSession, $hostDocKey, $participant, $shortLinkId, $confirmedClosedToken,
				)
				: $registry->beginReopen($documentSession, $hostDocKey, $reopenOwner, $participant, $shortLinkId)
			;
			if ($beginResult->isSuccess() || !$this->isDocumentLockTimeout($beginResult))
			{
				return $beginResult;
			}

			if (
				!$policy->hasBeginOpenAttemptsLeft($attempt)
				|| !$policy->fitsBeginOpenIntoBudget($clock(), $deadline)
			)
			{
				return $beginResult;
			}

			$lockSleeper(OpenRetryPolicy::BEGIN_OPEN_PAUSE_MICROSECONDS);
		}
	}

	/**
	 * Who the open speaks for: visitors of one public link share the local session, but each of them opens
	 * with a user of its own, and the attempt of one must be neither resumed by nor block another.
	 */
	private function resolveOpenParticipant(array $body, ?int $shortLinkId): ?string
	{
		$userId = $body['user']['id'] ?? null;
		if (!is_string($userId) || $userId === '')
		{
			return null;
		}

		$identity = ['open-participant', $userId];
		if ($shortLinkId !== null)
		{
			$identity[] = (string)$shortLinkId;
		}

		return OpenFingerprint::digest($identity);
	}

	private function isDocumentLockTimeout(Result $result): bool
	{
		foreach ($result->getErrors() as $error)
		{
			if ($error->getCode() === self::LOCK_TIMEOUT_ERROR_CODE)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Releases the pending attempt only through the finalization this controller made for the Result (see
	 * {@see self::hasDefinitiveOpenOutcome()}); any other refusal keeps the token with its snapshot, and the
	 * local session stays bound to it.
	 */
	private function cancelRegisteredOpen(
		SessionRegistry $registry,
		string $openToken,
		string $hostDocKey,
		Result $openResult,
		DocumentSession $documentSession,
		bool $definitiveRefusal = false,
		bool $discardAttempt = false,
	): Result
	{
		$finalization = $this->findOpenFinalization($openResult);
		if ($finalization !== null)
		{
			return $openResult->setData(['sessionIds' => $finalization['sessionIds'], 'hostDocKey' => $hostDocKey]);
		}

		if ($definitiveRefusal)
		{
			try
			{
				$finalizer = new TerminalSessionFinalizer();
				$cancel = $finalizer->withDocumentTransaction(
					$hostDocKey,
					static function () use ($registry, $openToken, $finalizer, $discardAttempt): Result {
						$cancel = $registry->cancelDefinitiveOpen($openToken, $discardAttempt);
						if (!$cancel->isSuccess())
						{
							return $cancel;
						}
						$finalize = $finalizer->finalizeSessions(
							$registry->getTerminatedSessionIds($cancel->getData()['sessionIds']),
						);

						return $finalize->isSuccess() ? $cancel : $finalize;
					},
				);
			}
			catch (\Throwable $exception)
			{
				$cancel = (new Result())->addError(new Error($exception->getMessage(), 'vibeoffice_registry_failed'));
			}
		}
		else
		{
			$cancel = $registry->cancelOpen($openToken);
		}
		if (!$cancel->isSuccess())
		{
			if ($this->capacityFallbackOutcome !== null
				|| ($documentSession->isEdit() && $this->isVerifiedCapacityFailure($this->originalOpenFailure)))
			{
				// Cleanup failure is separate from the verified cause and the actual VIEW refusal.
				return $openResult->setData($openResult->getData() + [
					'cleanup' => $cancel, 'hostDocKey' => $hostDocKey, 'openToken' => $openToken,
				]);
			}

			return $cancel->setData(['openErrors' => $openResult->getErrorMessages()]);
		}

		return $openResult->setData($cancel->getData() + ['hostDocKey' => $hostDocKey]);
	}

	/**
	 * ALG-RETRY: repeats `open` while the platform answers with a temporary refusal carrying a
	 * `Retry-After`, within one wall-clock budget of the whole cycle. The deadline limits the start
	 * of a new attempt, never the completion of one already running: an interrupted read leaves a
	 * live session on the platform and an error for the user, and no repeat cures that.
	 *
	 * The session type is untouched here - the decision on the outcome ({@see shouldDowngradeToView()})
	 * is taken by the caller once the cycle is over.
	 *
	 * The clock and the delay are parameters so that a test can drive the cycle without real pauses;
	 * the protocol client comes in already resolved for the same reason. The deadline is a parameter
	 * too: the caller has been spending the very same budget since it reserved the open, and a fresh
	 * one here would hand the cycle time the open no longer has.
	 */
	protected function openDocumentSessionWithRetries(
		DocumentSession $documentSession,
		ProtocolClientInterface $client,
		array $body,
		?OpenRetryPolicy $policy = null,
		?callable $clock = null,
		?callable $sleeper = null,
		?float $deadline = null,
		bool $validateFresh = false,
		?callable $admitSend = null,
		?callable $settleSend = null,
		?array $freshSharedDocument = null,
	): Result
	{
		$policy ??= OpenRetryPolicy::createFromConfiguration($this->getConfiguration());
		$clock ??= static fn(): float => hrtime(true) / 1e9;
		$sleeper ??= static function (int $microseconds): void
		{
			usleep($microseconds);
		};

		$docKey = HostDocumentKey::resolve($documentSession);
		$deadline ??= $clock() + $policy->getBudgetSeconds();
		if ($this->openingBudget !== null)
		{
			$deadline = min($deadline, $this->openingBudget->deadlineForOpen());
		}
		$attempt = 0;
		if ($this->openObservationScope !== null)
		{
			$this->openObservationScope->documentSession = $documentSession;
		}

		while (true)
		{
			$attempt++;
			$startedAt = $clock();
			$validation = $validateFresh
				? $this->validateFreshOpenSession($documentSession, $body['host_open_id'] ?? null) : null;
			if ($validation !== null && !$validation->isSuccess())
			{
				return $validation;
			}

			if ($this->openingBudget !== null && $this->openingBudget->remainingMs() === 0)
			{
				$this->recordOpenRefusal(OpenRefusalReason::DeadlineExceeded);

				return (new Result())->addError(new Error('Opening deadline exceeded.', 'vibeoffice_open_deadline'));
			}

			$admission = $admitSend === null ? null : $admitSend();
			if ($admission !== null && !$admission->isSuccess())
			{
				return $admission;
			}
			try
			{
				$admissionData = $admission?->getData() ?? [];
				$body = $admissionData['body'] ?? $body;
				$sendBody = $body;
				if (
					$freshSharedDocument !== null
					&& $admission !== null
					&& ($admissionData['sourceVersionDropped'] ?? false) !== true
				)
				{
					$sendBody = SharedOpenRequest::refreshSourceUrl($body, $freshSharedDocument, time());
				}
				if ($this->openObservationScope !== null)
				{
					$this->openObservationScope->attempts++;
					$this->openObservationScope->protocolContext->beginOpenAttempt();
				}
				$openDeadline = $this->openingBudget?->deadlineForOpen();
			}
			catch (\Throwable $exception)
			{
				if ($admission !== null && $settleSend !== null)
				{
					$settleSend((new Result())->addError(new Error(
						'Vibeoffice transport failed before a verified response.',
						'vibeoffice_transport_unknown',
						['requestSent' => false, 'responseVerified' => false],
					)));
				}

				throw $exception;
			}
			$openResult = $client->open($docKey, $sendBody, $openDeadline);
			// The legacy mapper defaults missing verification to true: capacity must use the raw result.
			$this->originalOpenFailure = $openResult->isSuccess() ? null : $openResult;
			if ($openResult->isSuccess())
			{
				return $openResult;
			}
			if ($settleSend !== null)
			{
				$settled = $settleSend($openResult);
				if (($settled['legacyTerminal'] ?? false) === true)
				{
					return $openResult;
				}
			}

			$receivedOpenRefusal = $this->isReceivedOpenRefusal($openResult);
			$errors = $this->mapOpenErrors($openResult->getErrors());
			$pause = $this->resolveRetryPause($errors, $policy, $attempt, $clock() - $startedAt);
			$pauseMicroseconds = $pause !== null ? $policy->scatterPauseMicroseconds($pause) : null;
			if (
				$pauseMicroseconds !== null
				&& $policy->fitsIntoBudget($clock(), $deadline, $pauseMicroseconds / 1_000_000)
			)
			{
				$sleeper($pauseMicroseconds);
				if ($policy->fitsIntoBudget($clock(), $deadline, 0.0))
				{
					continue;
				}
			}

			return (new Result())->addErrors($errors)->setData([
				'receivedOpenRefusal' => $receivedOpenRefusal,
				'temporaryOpenConflict' => $this->isReceivedTemporaryOpenConflict($openResult),
				'stuckOriginalOpen' => $this->isStuckOriginalOpen($openResult),
				'sentSourceVersion' => $sendBody['document']['source_version'] ?? null,
			]);
		}
	}

	private function isReceivedTemporaryOpenConflict(Result $result): bool
	{
		if ($result->isSuccess() || count($result->getErrors()) !== 1)
		{
			return false;
		}
		$data = $result->getErrors()[0]->getCustomData();
		return is_array($data) && ($data['responseVerified'] ?? null) === true
			&& ($data['httpStatus'] ?? null) === 409
			&& is_string($data['platformCode'] ?? null)
			&& OpenRetryPolicy::isTemporaryPlatformCode($data['platformCode']);
	}

	private function isReceivedOpenRefusal(Result $result): bool
	{
		if ($result->isSuccess() || count($result->getErrors()) !== 1)
		{
			return false;
		}

		$error = $result->getErrors()[0];
		$data = $error->getCustomData();
		if (
			!is_array($data)
			|| ($data['responseVerified'] ?? null) !== true
			|| !is_int($data['httpStatus'] ?? null)
			|| !is_string($data['platformCode'] ?? null)
		)
		{
			return false;
		}

		return match ($data['httpStatus'])
		{
			413 => in_array($data['platformCode'], ['request body too large', 'file_too_large'], true),
			422 => in_array($data['platformCode'], ['bad_params', 'unsupported_filetype', 'filetype_not_editable'], true),
			default => false,
		};
	}

	private function validateFreshOpenSession(DocumentSession $documentSession, ?string $openToken = null): Result
	{
		$fresh = DocumentSession::loadById($documentSession->getId());
		if ($fresh !== null && !$fresh->isActive())
		{
			$tokenToCheck = $openToken ?? OpenAttemptState::readLastToken(
				Document\Vibeoffice\DocumentSessionManager::extractVoMetadata($fresh),
			);
			if ($tokenToCheck !== null && (new SessionRegistry())->isLegacyTerminalToken($fresh, $tokenToCheck))
			{
				return (new Result())->addError(new Error(
					'The Vibeoffice session was closed while opening.', 'vibeoffice_session_closed',
				));
			}
		}
		$originalFile = $documentSession->getFile();
		$freshFile = $fresh?->getFile();
		if (
			!$fresh
			|| !$originalFile
			|| !$freshFile
			|| !$fresh->isActive()
			|| $fresh->getService() !== Models\DocumentService::Vibeoffice
			|| $fresh->getExternalHash() !== $documentSession->getExternalHash()
			|| $fresh->getObjectId() !== $documentSession->getObjectId()
			|| $fresh->getVersionId() !== $documentSession->getVersionId()
			|| $fresh->getType() !== $documentSession->getType()
			|| $fresh->getUserId() !== $documentSession->getUserId()
			|| HostDocumentKey::resolve($fresh) !== HostDocumentKey::resolve($documentSession)
			|| $freshFile->getName() !== $originalFile->getName()
			|| $freshFile->getExtension() !== $originalFile->getExtension()
		)
		{
			$this->recordOpenRefusal(OpenRefusalReason::SessionChanged);

			return (new Result())->addError(new Error(
				'Vibeoffice open identity changed.',
				'open_identity_mismatch',
			));
		}

		$link = $fresh->getContext()?->getExternalLink();
		$refusalReason = null;
		$checks = [];
		if ($link instanceof ExternalLink && $this->unifiedLinkAccessLevel === null)
		{
			$allowed = $this->canAccessExternalSession($fresh, $link, $refusalReason);
			if ($allowed && $fresh->isEdit())
			{
				$allowed = $link->allowEdit();
				$checks = ['session_can_read' => true, 'session_can_edit' => $allowed];
			}
		}
		elseif ($this->unifiedLinkAccessLevel !== null)
		{
			$accessLevel = $this->resolveConfigAccessLevel($fresh, $refusalReason);
			$allowed = $accessLevel->canRead();
			if ($refusalReason === null)
			{
				$checks = ['session_can_read' => $allowed];
				if ($allowed && $fresh->isEdit())
				{
					$allowed = $accessLevel->canEdit();
					$checks['session_can_edit'] = $allowed;
				}
			}
		}
		else
		{
			$allowed = $this->canAccessSession($fresh, $refusalReason, $checks);
			if ($checks !== [])
			{
				$refusalReason = OpenRefusalReason::AccessRevoked;
			}
		}
		if (!$allowed)
		{
			if ($refusalReason !== null || $checks !== [])
			{
				$this->recordOpenRefusal($refusalReason ?? OpenRefusalReason::AccessRevoked, $checks);
			}

			return (new Result())->addError(new Error('Vibeoffice access was revoked.', 'open_access_revoked'));
		}

		return new Result();
	}

	private function isTerminalOpenFailure(Result $result): bool
	{
		foreach ($result->getErrors() as $error)
		{
			if (!$error instanceof Error)
			{
				continue;
			}

			[, $platformCode] = $this->splitErrorCode($error);
			if (in_array($platformCode ?? $error->getCode(), self::TERMINAL_OPEN_CODES, true))
			{
				return true;
			}
			if ($platformCode !== null && !OpenRetryPolicy::isTemporaryPlatformCode($platformCode))
			{
				return true;
			}

			$data = $error->getCustomData();
			if (is_array($data) && ($data['requestSent'] ?? null) === false)
			{
				return true;
			}
			if (is_array($data) && ($data['responseVerified'] ?? null) === true)
			{
				if (OpenRetryPolicy::isTemporaryPlatformCode($platformCode))
				{
					return false;
				}

				$httpStatus = $this->normalizeHttpStatus($data['httpStatus'] ?? null);

				return !in_array($httpStatus, [409, 429, 502, 503, 504], true);
			}
		}

		return false;
	}

	/**
	 * The pause before repeating the refusal, or null when the cycle must stop: the attempt cap is
	 * reached, the platform code is not a temporary one, the platform asked for no delay, or it had
	 * already spent its own waiting on this attempt.
	 *
	 * @param Error[] $errors errors of the failed attempt, already mapped by {@see mapOpenErrors()}
	 */
	private function resolveRetryPause(
		array $errors,
		OpenRetryPolicy $policy,
		int $madeAttempts,
		float $attemptDurationSec,
	): ?int
	{
		if (!$policy->hasAttemptsLeft($madeAttempts))
		{
			return null;
		}

		$error = $this->firstOpenError($errors);
		if ($error === null)
		{
			return null;
		}

		if (!$policy->isRetryablePlatformCode($this->splitErrorCode($error)[1]))
		{
			return null;
		}

		$retryAfter = $this->extractRetryAfter($error);
		if ($retryAfter === null)
		{
			return null;
		}

		if ($policy->isLongAttempt($attemptDurationSec))
		{
			return null;
		}

		return $policy->resolvePauseSeconds($retryAfter);
	}

	/**
	 * @param Error[] $errors
	 */
	private function firstOpenError(array $errors): ?Error
	{
		$error = $errors[0] ?? null;

		return $error instanceof Error ? $error : null;
	}

	/**
	 * Extracts `session_id`/`editor_key`/`rev` of the attempt that succeeded and packs the signed
	 * config for the browser. Metadata of a failed attempt is never persisted.
	 */
	private function completeOpenedSession(
		DocumentSession $documentSession,
		SessionRegistry $registry,
		string $openToken,
		Result $openResult,
		?TerminalSessionFinalizerInterface $finalizer = null,
		?OpenSendRight $sendRight = null,
		bool $trustedTransport = false,
	): Result
	{
		$openConfig = $openResult->getData();
		if ($this->openObservationScope !== null)
		{
			$sessionId = $openConfig['session_id'] ?? null;
			$this->openObservationScope->platformSessionId = is_string($sessionId)
				&& preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/Di', $sessionId) === 1
					? strtolower($sessionId)
					: null;
		}
		$finalizer ??= new TerminalSessionFinalizer();
		$completeResult = $finalizer->withDocumentTransaction(
			HostDocumentKey::resolve($documentSession),
			function () use ($registry, $openToken, $openConfig, $finalizer, $sendRight, $trustedTransport): Result {
				if ($sendRight !== null)
				{
					// The linear point of the success: a stop committed before it admits no config.
					$settle = $registry->settleOpenSend(
						$sendRight,
						$trustedTransport,
						untrustedSuccess: !$trustedTransport,
						finalizeLegacyTerminal: $trustedTransport,
					);
					if (!$settle->isSuccess())
					{
						return $settle;
					}
					$settled = $settle->getData();
					if (!$settled['configAllowed'] && !($settled['revoked'] ?? false))
					{
						$finalize = $settled['finalized']
							? $finalizer->finalizeSessions(($settled['legacyTerminal'] ?? false) === true
								? $settled['sessionIds'] : $registry->getTerminatedSessionIds($settled['sessionIds']))
							: new Result();

						$stopped = ['terminal' => ($settled['legacyTerminal'] ?? false) === true,
							'stopped' => true, 'settlement' => $settled];

						return $finalize->isSuccess() ? (new Result())->setData($stopped) : $finalize;
					}
				}
				$complete = $registry->completeOpen($openToken, $this->extractSessionMetadata($openConfig), $trustedTransport);
				if (!$complete->isSuccess() || !$complete->getData()['terminal'])
				{
					return $complete;
				}
				$finalize = $finalizer->finalizeSessions($complete->getData()['sessionIds']);

				return $finalize->isSuccess() ? $complete : $finalize;
			},
		);
		if (!$completeResult->isSuccess())
		{
			$this->recordOpenRefusal(OpenRefusalReason::OpenCompletionFailed);
			self::markOpenObservationFailure($this->openObservationScope, 'open_failed', true);

			return $completeResult;
		}
		if (($completeResult->getData()['configAllowed'] ?? true) === false)
		{
			$this->recordOpenRefusal(OpenRefusalReason::OpenConfigAccessDenied);

			return (new Result())->addError(new Error('The editing source is unavailable.', 'vibeoffice_access_denied'));
		}
		$state = (new Document\Vibeoffice\DocumentStateRepository())->getByKey(HostDocumentKey::resolve($documentSession));
		if (Document\Vibeoffice\SharedSessionScope::version($state) === 1
			&& !($completeResult->getData()['terminal'] ?? false))
		{
			$validated = $registry->validateSharedConfig($openToken);
			if (!$validated->isSuccess())
			{
				$reason = ($completeResult->getData()['stopped'] ?? false)
					? OpenRefusalReason::OpenStopped
					: ($this->firstOpenError($validated->getErrors())?->getCode() === 'vibeoffice_access_denied'
						? OpenRefusalReason::OpenConfigAccessDenied
						: OpenRefusalReason::OpenConfigValidationFailed)
				;
				$this->recordOpenRefusal($reason);

				return $validated;
			}
		}
		if ($completeResult->getData()['stopped'] ?? false)
		{
			$this->recordOpenRefusal(OpenRefusalReason::OpenStopped);
			$settled = $completeResult->getData()['settlement'];
			$terminal = ($settled['legacyTerminal'] ?? false) === true;

			return (new Result())
				->addError(new Error(
					'The Vibeoffice open attempt was stopped before its answer.',
					$terminal ? 'vibeoffice_session_closed' : SessionRegistry::ERROR_CODE_OPEN_UNRESOLVED,
				))
				->setData(['terminal' => $terminal,
					'finalization' => !$terminal && $settled['finalized'] ? $settled : null])
			;
		}
		if ($completeResult->getData()['terminal'])
		{
			$this->recordOpenRefusal(OpenRefusalReason::OpenStopped);

			return $completeResult->addError(new Error(
				'The Vibeoffice session was closed while opening.',
				'vibeoffice_session_closed',
			));
		}

		if ($this->openObservationScope !== null)
		{
			$this->openObservationScope->result = 'ok';
			$this->openObservationScope->code = null;
		}

		return (new Result())->setData([
			'editorConfig' => new EditorConfigResponse($openConfig, $documentSession->getExternalHash()),
		]);
	}

	/**
	 * Assembles the open-body for `POST /v1/documents/{docKey}/open` (API-OPEN).
	 *
	 * `document.url` is the absolute, host-signed egress URL the platform itself pulls
	 * to fetch the current source ([P3.T3]); it must be reachable from the DS fleet,
	 * not from the browser. On a join of a live session the platform ignores
	 * `document.url`/`document.filetype`, so they are omitted there.
	 */
	protected function buildOpenBody(
		DocumentSession $documentSession,
		Disk\File $file,
		bool $withDocumentSource,
		bool $canDownload = true,
	): array
	{
		// P8.T2 (ALG-EXTERNAL-GRANT): a session reached through a public external link is
		// authorized by the link, not by a CurrentUser (which is absent for an anonymous visitor).
		// The user identity and grant of the open-body then come from the link, not from the user.
		$link = $documentSession->getContext()?->getExternalLink();
		if ($link instanceof ExternalLink && $this->unifiedLinkAccessLevel === null)
		{
			$body = $this->buildExternalUserAndGrant($documentSession, $link);
		}
		else
		{
			$currentUser = $this->getCurrentUser();
			$body = [
				'user' => [
					'id' => (string)$currentUser->getId(),
					'name' => $currentUser->getFormattedName(),
				],
				'grant' => [
					'mode' => $this->unifiedLinkAccessLevel === null
						? (new Document\Vibeoffice\GrantMapper())->resolveForSession($documentSession, $currentUser)
						: (new Document\Vibeoffice\GrantMapper())->mapFromRights(
							$documentSession->isEdit() && $this->unifiedLinkAccessLevel->canEdit(),
						),
				],
			];
		}

		$body['document'] = [
			'title' => $file->getName(),
			'permissions' => [
				'chat' => false,
			],
		];
		if (!$canDownload)
		{
			$body['document']['permissions']['download'] = false;
			$body['document']['permissions']['print'] = false;
		}
		$body['editor'] = [
			'lang' => (string)(Context::getCurrent()?->getLanguage() ?? 'en'),
		];

		// `editor.ui.shell` names the design: the platform passes it into the signed `editorConfig.ui`
		// (API-OPEN), and the DS image starts the VibeOffice shell on it. Every open through VibeOffice
		// carries it, whatever the format or the channel.
		$body['editor']['ui'] = [
			'shell' => self::EDITOR_UI_SHELL,
		];

		// Point #4 (messenger-call, compact editor): when the session was opened with a compact
		// request (persisted into CONTEXT.vo by loadDocumentEditor), send the optional `editor.ui.mode`
		// so the platform injects the compact-chrome flags into the signed `editorConfig.customization`
		// before it returns the verbatim config (API-OPEN). Only "compact" is recognised; for a full
		// layout (the default, e.g. every open outside a call) the mode is omitted (fail-safe).
		if ($this->resolveEditorMode($documentSession) === Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_COMPACT)
		{
			$body['editor']['ui']['mode'] = 'compact';
		}

		if ($withDocumentSource)
		{
			// A version-bound session (versionId !== null) streams that version's content and
			// its filetype; a current-file session (versionId === null) builds the egress URL
			// without a versionId and takes the filetype from the file — byte-for-byte as before.
			$versionId = $documentSession->getVersionId();
			$sourceVersion = null;
			$boundSourceVersion = null;
			if ($documentSession->isVersion())
			{
				$sourceVersion = EgressUrlSignatureCheck::versionSourceVersion(
					(int)$versionId,
					(int)$documentSession->getVersion()?->getFileId(),
				);
			}
			else
			{
				$current = $this->fetchMasterSource((int)$file->getId());
				if ($current !== null && $current['GLOBAL_CONTENT_VERSION'] !== null)
				{
					$sourceVersion = EgressUrlSignatureCheck::sourceVersion(
						(int)$current['FILE_ID'],
						(int)$current['GLOBAL_CONTENT_VERSION'],
					);
					$boundSourceVersion = $sourceVersion;
				}
			}
			$body['document']['url'] = $this->buildSignedEgressUrl(
				$documentSession->getExternalHash(),
				$versionId,
				$boundSourceVersion,
			);
			$body['document']['filetype'] = $documentSession->isVersion()
				? ((string)($documentSession->getVersion()?->getExtension() ?? $file->getExtension()))
				: $file->getExtension();
			if ($sourceVersion !== null)
			{
				$body['document']['source_version'] = $sourceVersion;
			}
		}

		return $body;
	}

	protected function resignReplayedSourceUrl(
		DocumentSession $documentSession,
		array $savedBody,
		array $currentBody,
	): ?string
	{
		if ($documentSession->isVersion() || !isset($currentBody['document']['url']))
		{
			return $currentBody['document']['url'] ?? null;
		}
		$sourceVersion = $savedBody['document']['source_version'] ?? null;

		return $this->buildSignedEgressUrl(
			$documentSession->getExternalHash(),
			null,
			is_string($sourceVersion) ? $sourceVersion : null,
		);
	}

	/**
	 * The request as it was built before document.source_version: without the field and with the egress
	 * URL of the current file signed without a source version. Null when the request has no such field.
	 */
	private function withoutSourceVersion(DocumentSession $documentSession, array $request): ?array
	{
		if (!array_key_exists('source_version', $request['document'] ?? []))
		{
			return null;
		}
		unset($request['document']['source_version']);
		if (isset($request['document']['url']) && !$documentSession->isVersion())
		{
			$request['document']['url'] = $this->buildSignedEgressUrl($documentSession->getExternalHash());
		}

		return $request;
	}

	protected function resignRecoveredSourceUrl(
		DocumentSession $documentSession,
		array $request,
		array $recovery,
	): string
	{
		$sourceVersion = $request['document']['source_version'] ?? null;

		return $this->buildSignedEgressUrl(
			$documentSession->getExternalHash(),
			sourceVersion: is_string($sourceVersion)
				? $sourceVersion
				: EgressUrlSignatureCheck::sourceVersion($recovery['expectedFileId'], $recovery['contentVersion']),
		);
	}

	/**
	 * Resolves the editor visual mode persisted for the session by {@see self::loadDocumentEditor()}
	 * (under CONTEXT.vo.editorMode). The config channel resolves the session by hash alone, so this
	 * is the only carrier of the compact request into {@see self::buildOpenBody()}. Absent metadata
	 * (every open outside a call, and every external/unified-link channel that never persists it)
	 * yields the full-editor default ({@see Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL}).
	 */
	protected function resolveEditorMode(DocumentSession $documentSession): int
	{
		$voMetadata = Document\Vibeoffice\DocumentSessionManager::extractVoMetadata($documentSession);
		$editorMode = $voMetadata[Document\Vibeoffice\DocumentSessionManager::CONTEXT_VO_EDITOR_MODE_KEY] ?? null;

		return $editorMode !== null
			? (int)$editorMode
			: Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL;
	}

	/**
	 * Builds the `user`/`grant` part of the open-body for an external-link session (Q-4 / ALG-EXTERNAL-GRANT).
	 *
	 * - grant: resolved from the ExternalLink ({@see Document\Vibeoffice\GrantMapper::resolveForExternalLink()}),
	 *   never from a CurrentUser — `edit` only if the (edit) session and the link both allow it.
	 * - user.id: for an edit session the external-link component has already converted the guest into a
	 *   real `document_editor` user before the open (as OnlyOffice does in `processActionGoToEdit`), so the
	 *   session already carries that real uid; for a view session there is no real user, so we synthesize a
	 *   stable per-session guest id (`'~'+random`, mirroring the board anonymous-id precedent). The platform
	 *   protocol accepts an arbitrary string `user.id`.
	 * - user.name: the generic guest display name.
	 */
	protected function buildExternalUserAndGrant(DocumentSession $documentSession, ExternalLink $link): array
	{
		$grantMode = (new Document\Vibeoffice\GrantMapper())->resolveForExternalLink($documentSession, $link);

		if ($documentSession->isEdit() && !GuestUser::isGuestUserId($documentSession->getUserId()))
		{
			// Edit: the real document_editor uid the external-link edit flow already logged in.
			$userId = (string)$documentSession->getUserId();
		}
		else
		{
			$userId = $this->getStableGuestUserId();
		}

		return [
			'user' => [
				'id' => $userId,
				'name' => GuestUser::create()->getName(),
			],
			'grant' => [
				'mode' => $grantMode,
			],
		];
	}

	/**
	 * Stable per-session synthetic guest id (`'~'+random`) for an anonymous view open, mirroring the
	 * board anonymous-id precedent ({@see \CDiskExternalLinkComponent::getOrCreateAnonymousUserIdForBoard()}).
	 * Deterministic within a session so repeated opens of the same public view keep one `user.id`.
	 */
	private function getStableGuestUserId(): string
	{
		$session = \Bitrix\Main\Application::getInstance()->getSession();
		$sessionKey = 'VIBEOFFICE_ANONYMOUS_USER_ID';

		if ($session->get($sessionKey) === null)
		{
			$session->set($sessionKey, '~' . \Bitrix\Main\Security\Random::getString(12));
		}

		return (string)$session->get($sessionKey);
	}

	/**
	 * Extracts only the metadata host needs to re-issue the config / drain (Q-3):
	 * `session_id`, last `editor_key`, `rev`. Failover/refresh itself is driven by the
	 * frontend helper over SSE. The extraction lives here so the open-logic stays
	 * self-contained; the CONTEXT write is done by DocumentSessionManager.
	 *
	 * @return array<string, mixed> the metadata subset to persist.
	 */
	protected function extractSessionMetadata(array $openConfig): array
	{
		return array_filter([
			'session_id' => $openConfig['session_id'] ?? null,
			'editor_key' => $openConfig['editor_key'] ?? null,
			'rev' => $openConfig['rev'] ?? null,
			'joined' => $openConfig['joined'] ?? null,
		], static fn($value) => $value !== null);
	}

	public function egressDocumentAction(Models\DocumentSession $documentSession, ?int $versionId = null,
		?string $sourceVersion = null): HttpResponse
	{
		// P3.T3: stream the current Disk file content (or a specific version, for the
		// version-history panel) to the platform. The signature has already been
		// verified by EgressUrlSignatureCheck; we do NOT re-open the session here.
		//
		// The consumer is the DS fleet (server-to-server), not a browser, so on a
		// missing file/version we return a bare 404 (empty body) instead of the Engine
		// JSON error envelope — mirroring how OnlyOffice `download` serves a raw stream.
		$startedAt = hrtime(true);
		$hostDocumentKey = HostDocumentKey::resolve($documentSession);
		$facts = [
			'source_version_prefix' => $sourceVersion !== null ? substr($sourceVersion, 0, 12) : null,
			'document_correlation_id' => $this->egressCorrelationId($hostDocumentKey),
			'version_request' => (int)$versionId > 0,
		];
		$state = (new Document\Vibeoffice\DocumentStateRepository())->getByKey($hostDocumentKey);
		if ($state && (Document\Vibeoffice\SharedSessionScope::version($state) !== 0)
			&& Document\Vibeoffice\SharedSessionScope::filter([$documentSession], $state) === [])
		{
			return $this->refuseEgress('scope_refused', $startedAt, $facts);
		}
		$file = $documentSession->getFile();
		if (!$file)
		{
			return $this->refuseEgress('not_found', $startedAt, $facts);
		}
		if ($sourceVersion !== null)
		{
			$pool = Application::getInstance()->getConnectionPool();
			$pool->useMasterOnly(true);
			try
			{
				$current = $this->fetchMasterSource((int)$documentSession->getObjectId());
				if (!$current || $current['GLOBAL_CONTENT_VERSION'] === null)
				{
					return $this->refuseEgress('not_found', $startedAt, $facts);
				}
				if ($versionId !== null || $documentSession->isVersion()
					|| !hash_equals($sourceVersion,
						EgressUrlSignatureCheck::sourceVersion((int)$current['FILE_ID'], (int)$current['GLOBAL_CONTENT_VERSION'])))
				{
					return $this->refuseEgress('source_changed', $startedAt, $facts);
				}

				return $this->serveEgress((int)$current['FILE_ID'], $file->getName(), $startedAt, $facts);
			}
			finally
			{
				$pool->useMasterOnly(false);
			}
		}

		if ($versionId)
		{
			$version = Disk\Version::loadById($versionId);
			if (!$version || (int)$version->getObjectId() !== $documentSession->getObjectId())
			{
				return $this->refuseEgress('not_found', $startedAt, $facts);
			}

			return $this->serveEgress((int)$version->getFileId(), $version->getName(), $startedAt, $facts);
		}

		return $this->serveEgress((int)$file->getFileId(), $file->getName(), $startedAt, $facts);
	}

	private function fetchMasterSource(int $objectId): ?array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$row = Disk\Internals\FileTable::query()
				->setSelect(['FILE_ID', 'GLOBAL_CONTENT_VERSION', 'DELETED_TYPE'])
				->where('ID', $objectId)
				->fetch()
			;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		return is_array($row) ? $row : null;
	}

	private function egressCorrelationId(string $hostDocumentKey): ?string
	{
		try
		{
			return DiagnosticContext::documentCorrelationId($hostDocumentKey);
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function refuseEgress(string $result, int $startedAt, array $facts): HttpResponse
	{
		$this->logEgress(['result' => $result, 'httpStatus' => 404] + $facts, $startedAt);

		return $this->bareNotFound();
	}

	private function serveEgress(int $fileId, string $name, int $startedAt, array $facts): HttpResponse
	{
		$response = Response\BFile::createByFileId($fileId, $name);
		Application::getInstance()->addBackgroundJob(function () use ($fileId, $startedAt, $facts): void
		{
			try
			{
				$stored = \Bitrix\Main\FileTable::getRow([
					'select' => ['FILE_SIZE', 'HANDLER_ID'],
					'filter' => ['=ID' => $fileId],
				]);
				$this->logEgress([
					'result' => 'ok',
					'httpStatus' => 200,
					'file_size' => $stored ? (int)$stored['FILE_SIZE'] : null,
					'bytes_sent' => null,
					'client_aborted' => connection_aborted() === 1,
					'storage' => $stored ? ((int)$stored['HANDLER_ID'] > 0 ? 'cloud' : 'local') : null,
					'delivery' => \Bitrix\Main\Config\Option::get('main', 'bx_fast_download', 'N') === 'Y'
						? 'x_accel' : 'php',
				] + $facts, $startedAt);
			}
			catch (\Throwable)
			{
			}
		});

		return $response;
	}

	private function logEgress(array $fields, int $startedAt): void
	{
		$durationMs = max(0, (int)((hrtime(true) - $startedAt) / 1_000_000));
		$level = ($fields['result'] ?? null) === 'ok' && $durationMs < 10000 ? 'info' : 'warning';
		LoggerProvider::get('disk.vibeoffice.protocol')->log(
			$level,
			'vibeoffice egress',
			['duration_ms' => $durationMs] + $fields,
		);
	}

	/**
	 * Returns a bare 404 (empty body, no Engine JSON envelope) for the egress
	 * endpoint, which is consumed server-to-server by the platform.
	 */
	private function bareNotFound(): HttpResponse
	{
		$response = new HttpResponse();
		$response->setStatus('404 Not Found');

		return $response;
	}

	/**
	 * P3.T4: signs version-history URLs through the platform (API-SIGNURLS).
	 *
	 * Builds `items[]` from the file version history (`b_disk_version`), each carrying a
	 * host-signed egress URL of that version's content, asks the platform to re-sign them
	 * and returns the ready `setHistoryData` objects for the api.js history panel.
	 *
	 * @param array $versions version descriptors from the frontend: list of `{ versionId, key, previousVersionId? }`.
	 */
	public function signVersionUrlsAction(Models\DocumentSession $documentSession, array $versions): ?array
	{
		// Internal channel must not serve a session carried by an ExternalLink context: that channel
		// is getEditorConfigForExternalLinkAction, which validates the link's expiry/password/allowEdit.
		// canAccessSession→canEdit()→ExternalLink::allowEdit() would otherwise sign the full version
		// history for any authenticated user holding the session hash, regardless of file rights and
		// wider than the external link itself grants (the history is intentionally not exposed by link).
		if ($documentSession->getContext()?->getExternalLink() instanceof ExternalLink)
		{
			return $this->showNotFoundConfig();
		}

		// Re-check rights on the resolved session, do not trust the hash alone (same rule as
		// getEditorConfig): the signed egress URLs are pulled later WITHOUT authentication,
		// so revoked file rights must cut the issuance here. Such a URL hands the bytes over,
		// which makes it a download: a reader under a download ban gets none.
		if (
			!$this->canAccessSession($documentSession)
			|| !$this->canReadFileByCurrentUser($documentSession)
			|| !$this->canDownloadByCurrentUser($documentSession)
		)
		{
			return $this->showNotFoundConfig();
		}

		if (count($versions) > self::MAX_VERSIONS_PER_REQUEST)
		{
			$this->addError(new Error('Too many version descriptors requested.', 'validation'));

			return null;
		}

		if (!$documentSession->isActive())
		{
			$this->addError(new Error('Document is not active.', 'not_active'));

			return null;
		}

		$file = $documentSession->getFile();
		if (!$file)
		{
			$this->addError(new Error('Could not find file for this document session.'));

			return null;
		}

		try
		{
			$client = $this->getProtocolClient();
			// buildVersionItems signs egress URLs; an empty api-secret makes signing
			// throw (kept in lockstep with the egress denial).
			$items = $this->buildVersionItems($documentSession, $versions);
		}
		catch (\Throwable $e)
		{
			$this->addError(new Error($e->getMessage()));

			return null;
		}

		if (!$items)
		{
			$this->addError(new Error('No resolvable versions.', 'validation'));

			return null;
		}

		$signResult = $client->signVersionUrls(HostDocumentKey::resolve($documentSession), ['items' => $items]);
		if (!$signResult->isSuccess())
		{
			$this->addErrors($signResult->getErrors());

			return null;
		}

		$data = $signResult->getData();

		return is_array($data['items'] ?? null) ? $data['items'] : [];
	}

	/**
	 * Resolves the frontend version descriptors into API-SIGNURLS `items[]`, each with a
	 * host-signed egress URL of the version content. Versions of another file are skipped.
	 */
	protected function buildVersionItems(Models\DocumentSession $documentSession, array $versions): array
	{
		$objectId = $documentSession->getObjectId();
		$documentSessionHash = $documentSession->getExternalHash();

		// Batch-load every referenced version (own + previous) in one query, keyed by id and
		// restricted to this file's object — avoids the up-to-2N point selects of loadById.
		$versionsById = $this->loadVersionsForItems($versions, $objectId);

		$items = [];
		foreach ($versions as $descriptor)
		{
			if (!is_array($descriptor))
			{
				continue;
			}

			$versionId = (int)($descriptor['versionId'] ?? 0);
			$version = $versionsById[$versionId] ?? null;
			if (!$version)
			{
				continue;
			}

			$item = [
				'version' => (int)$version->getGlobalContentVersion(),
				'key' => (string)($descriptor['key'] ?? ''),
				'fileType' => $version->getExtension(),
				'url' => $this->buildSignedEgressUrl($documentSessionHash, $versionId),
			];

			$previousVersionId = (int)($descriptor['previousVersionId'] ?? 0);
			if ($previousVersionId > 0)
			{
				$previousVersion = $versionsById[$previousVersionId] ?? null;
				if ($previousVersion)
				{
					$item['previous'] = [
						'key' => (string)($descriptor['previousKey'] ?? ''),
						'fileType' => $previousVersion->getExtension(),
						'url' => $this->buildSignedEgressUrl($documentSessionHash, $previousVersionId),
					];
				}
			}

			$items[] = $item;
		}

		return $items;
	}

	/**
	 * Loads all versions referenced by the descriptors (both `versionId` and
	 * `previousVersionId`) in a single query, keyed by id and restricted to $objectId. Replaces
	 * the per-descriptor {@see Disk\Version::loadById()} (up to 2N point selects per call).
	 *
	 * @param array $versions version descriptors from the frontend.
	 *
	 * @return array<int, Disk\Version> version model keyed by its id.
	 */
	private function loadVersionsForItems(array $versions, ?int $objectId): array
	{
		$ids = [];
		foreach ($versions as $descriptor)
		{
			if (!is_array($descriptor))
			{
				continue;
			}

			$versionId = (int)($descriptor['versionId'] ?? 0);
			if ($versionId > 0)
			{
				$ids[$versionId] = true;
			}

			$previousVersionId = (int)($descriptor['previousVersionId'] ?? 0);
			if ($previousVersionId > 0)
			{
				$ids[$previousVersionId] = true;
			}
		}

		if (!$ids)
		{
			return [];
		}

		$versionsById = [];
		foreach (Disk\Version::loadBatchById(array_keys($ids)) as $version)
		{
			if ((int)$version->getObjectId() === (int)$objectId)
			{
				$versionsById[(int)$version->getId()] = $version;
			}
		}

		return $versionsById;
	}

	public function confirmClosedOutcomeAction(): HttpResponse
	{
		$token = $this->getRequest()->getPost(Document\Vibeoffice\HistoricalEditConfirmation::TOKEN_FIELD);
		if (!is_string($token))
		{
			return $this->historicalConfirmationUnavailable();
		}
		$retryUrl = (string)$this->getActionUri('confirmClosedOutcome');
		$operation = $this->admissionOpeningOperation($this->admissionRetryScope($retryUrl));
		$budget = new Document\Vibeoffice\OpeningBudget(
			ServiceLocator::getInstance()->get('disk.vibeofficeConfiguration')->getOpenBudgetSeconds() * 1000,
			remainingMs: $operation->remainingMs(),
		);
		$result = (new Document\Vibeoffice\HistoricalEditConfirmation())->confirm($token, $budget);
		if (!$result->isSuccess())
		{
			$verified = $result->getData()['verifiedContext'] ?? null;
			if ($verified === null)
			{
				return $this->historicalConfirmationUnavailable();
			}

			$retryConfirmation = !$operation->isExhausted()
				&& $result->getErrorCollection()->getErrorByCode(SessionRegistry::ERROR_CODE_BUSY) !== null;
			if ($retryConfirmation)
			{
				$navigation = $this->admissionRetryNavigation($retryUrl, $operation);
				$navigation['OPEN_RETRY_URL'] = $navigation['OPEN_AUTOMATIC_RETRY_URL'];
				$navigation['OPEN_ADMISSION_RETRY_POST'] = [
					Document\Vibeoffice\HistoricalEditConfirmation::TOKEN_FIELD => $token,
					'sessid' => bitrix_sessid(),
				];

				return $this->historicalConfirmationUnavailable($result, $navigation, true);
			}

			$navigation = [];
			$freshUrl = $this->historicalEditUrl($verified);
			if ($freshUrl !== null)
			{
				$navigation['OPEN_RETRY_URL'] = $freshUrl;
			}
			$viewUrl = $this->historicalViewUrl($verified);
			if ($viewUrl !== null)
			{
				$navigation['OPEN_ADMISSION_VIEW_URL'] = $viewUrl;
			}
			if (empty($verified['externalLinkId']))
			{
				$attachedId = $verified['attachedId'] ?? null;
				$file = Disk\File::loadById($verified['objectId']);
				if (!$attachedId && $file !== null && !$file->isLink())
				{
					$navigation['SAVED_VERSION_PREVIEW_FILE'] = $file;
				}
			}

			return $this->historicalConfirmationUnavailable($result, $navigation, false);
		}
		$url = $this->historicalEditUrl($result->getData());

		return $url === null ? $this->historicalConfirmationUnavailable() : $this->redirectTo($url);
	}

	private function isDirectManualExternalFileLink(ExternalLink $link, Disk\File $file): bool
	{
		$linkObject = $link->getObject();

		return $link->getType() === ExternalLink::TYPE_MANUAL
			&& $linkObject instanceof Disk\File
			&& !$linkObject->isDeleted()
			&& (int)$linkObject->getRealObjectId() === (int)$file->getRealObjectId()
			&& (int)$link->getVersionId() === 0
		;
	}

	private function historicalEditUrl(array $scope): ?string
	{
		$file = Disk\File::loadById($scope['objectId']);
		if ($file === null || $file->isDeleted())
		{
			return null;
		}
		$attachedId = $scope['attachedId'] ?? null;
		$options = ['exactMode' => true, 'attachedId' => $attachedId];
		$urlManager = Driver::getInstance()->getUrlManager();
		if (isset($scope['externalLinkId']))
		{
			$link = ExternalLink::loadById($scope['externalLinkId']);
			if ($link === null || $link->isExpired())
			{
				return null;
			}
			if (!$this->isDirectManualExternalFileLink($link, $file))
			{
				return null;
			}
			if (!$file->supportsUnifiedLink())
			{
				return $urlManager->getUrlExternalLink([
					'hash' => $link->getHash(), 'action' => 'goToEdit',
				]);
			}
			$options['additionalQueryParams'] = [
				ExternalLinkContext::getParameterName() => ExternalLinkContext::create($link, $file, $attachedId),
			];
		}
		return $file->supportsUnifiedLink()
			? $urlManager->getUnifiedEditLink($file, $options)
			: (string)$this->getActionUri('loadDocumentEditor', [
				'objectId' => (int)$file->getId(), 'attachedObjectId' => $attachedId,
			]);
	}

	private function historicalViewUrl(array $scope): ?string
	{
		$file = Disk\File::loadById($scope['objectId']);
		if ($file === null || $file->isDeleted())
		{
			return null;
		}
		$attachedId = $scope['attachedId'] ?? null;
		$options = ['exactMode' => true, 'noRedirect' => true, 'attachedId' => $attachedId];
		$urlManager = Driver::getInstance()->getUrlManager();
		if (isset($scope['externalLinkId']))
		{
			$link = ExternalLink::loadById($scope['externalLinkId']);
			if ($link === null || $link->isExpired())
			{
				return null;
			}
			if (!$this->isDirectManualExternalFileLink($link, $file))
			{
				return null;
			}
			if (!$file->supportsUnifiedLink())
			{
				return $urlManager->getUrlExternalLink([
					'hash' => $link->getHash(),
					'action' => 'default',
					UrlGenerator::QUERY_PARAM_EXACT_MODE => 'Y',
				]);
			}
			$options['additionalQueryParams'] = [
				ExternalLinkContext::getParameterName() => ExternalLinkContext::create($link, $file, $attachedId),
			];
		}

		return $file->supportsUnifiedLink()
			? $urlManager->getUnifiedLink($file, $options)
			: (string)$this->getActionUri('loadDocumentViewer', [
				'objectId' => (int)$file->getId(), 'attachedObjectId' => $attachedId,
			]);
	}

	private function historicalConfirmationUnavailable(
		?Result $result = null,
		array $navigation = [],
		bool $retryConfirmation = false,
	): HttpResponse
	{
		$result ??= (new Result())->addError(new Error(
			'Historical editing confirmation is unavailable.', 'vibeoffice_historical_confirmation_unavailable',
		));

		return $this->renderEditAdmissionScreen(Document\Vibeoffice\OpenFailureScreen::confirmationParameters(
			$result, $navigation, $retryConfirmation,
		));
	}

	private function editAdmissionFailureResponse(
		Result $admission,
		Disk\File $file,
		?Disk\AttachedObject $attachment,
		bool $directOpen,
		int $editorMode = Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL,
		?DocumentSession $viewSession = null,
		?Document\Vibeoffice\OpeningOperation $operation = null,
	): HttpResponse
	{
		$routes = UrlManager::getInstance();
		$arguments = [
			'objectId' => (int)$file->getId(),
			'attachedObjectId' => $attachment?->getId(),
			'editorMode' => $editorMode,
		];
		$retryUrl = $this->editAdmissionRetryUrl($file, $attachment, $editorMode, $viewSession);
		$operation ??= $this->admissionOpeningOperation($this->admissionRetryScope($retryUrl));
		$viewUrl = $routes->create('disk.controller.vibeoffice.loadDocumentViewer', $arguments);
		if ($viewSession !== null)
		{
			$sessionArguments = [
				'documentSessionId' => $viewSession->getId(),
				'documentSessionHash' => $viewSession->getExternalHash(),
			];
			$viewUrl = $routes->create('getSliderContent', $sessionArguments + [
				'c' => 'bitrix:disk.file.editor-vibeoffice',
				'mode' => Router::COMPONENT_MODE_AJAX,
			]);
		}
		$parameters = Document\Vibeoffice\OpenFailureScreen::admissionParameters(
			$admission,
			$this->admissionRetryNavigation($retryUrl, $operation) + [
				'OPEN_ADMISSION_RETRY_POST' => $viewSession !== null ? ['sessid' => bitrix_sessid()] : null,
				'OPEN_ADMISSION_VIEW_URL' => (string)$viewUrl,
				'SAVED_VERSION_PREVIEW_FILE' => $directOpen && !$file->isLink() ? $file : null,
			],
			$this->openObservationScope?->protocolContext?->getTraceId(),
			$operation,
		);
		$token = Document\Vibeoffice\HistoricalEditConfirmation::tokenFromResult($admission);
		if ($token !== null)
		{
			$parameters = Document\Vibeoffice\HistoricalEditConfirmation::screenParameters(
				$token, $directOpen ? $file : null,
			) + $parameters;
		}
		self::markOpenObservationFailure($this->openObservationScope, 'open_load_refused');

		return $this->renderEditAdmissionScreen($parameters);
	}

	private function editAdmissionRetryUrl(
		Disk\File $file,
		?Disk\AttachedObject $attachment,
		int $editorMode = Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL,
		?DocumentSession $viewSession = null,
	): string
	{
		$routes = UrlManager::getInstance();

		return $viewSession === null
			? (string)$routes->create('disk.controller.vibeoffice.loadDocumentEditor', [
				'objectId' => (int)$file->getId(),
				'attachedObjectId' => $attachment?->getId(),
				'editorMode' => $editorMode,
			])
			: (string)$routes->create('disk.controller.vibeoffice.loadDocumentEditorByViewSession', [
				'documentSessionId' => $viewSession->getId(),
				'documentSessionHash' => $viewSession->getExternalHash(),
			])
		;
	}

	private function openingBudgetForAdmission(
		Document\Vibeoffice\OpeningOperation $operation,
	): Document\Vibeoffice\OpeningBudget
	{
		$this->openingBudget = ($this->openingBudget ?? new Document\Vibeoffice\OpeningBudget(
			$this->getConfiguration()->getOpenBudgetSeconds() * 1000,
		))->limitedTo($operation->remainingMs());

		return $this->openingBudget;
	}

	private function admissionRetryScope(string $retryUrl): array
	{
		return [
			'channel' => 'controller-admission',
			'route' => $retryUrl,
			'userId' => (int)$this->getCurrentUser()->getId(),
		];
	}

	private function admissionOpeningOperation(array $scope): Document\Vibeoffice\OpeningOperation
	{
		$token = $this->getRequest()->getQuery(Document\Vibeoffice\OpeningBudgetToken::QUERY_PARAMETER);

		return (new Document\Vibeoffice\OpeningBudgetToken())->operationForRequest($token, $scope);
	}

	private function admissionRetryNavigation(
		string $retryUrl,
		?Document\Vibeoffice\OpeningOperation $operation = null,
	): array
	{
		$scope = $this->admissionRetryScope($retryUrl);
		$operation ??= $this->admissionOpeningOperation($scope);
		$automaticRetry = (new Uri($retryUrl))->addParams([
			Document\Vibeoffice\OpeningBudgetToken::QUERY_PARAMETER
				=> (new Document\Vibeoffice\OpeningBudgetToken())->issue(null, $scope, $operation),
		]);

		return [
			'OPEN_RETRY_URL' => $retryUrl,
			'OPEN_AUTOMATIC_RETRY_URL' => $automaticRetry->getUri(),
			'OPEN_OPERATION_REMAINING_MS' => $operation->remainingMs(),
			'OPENING_OPERATION' => $operation,
		];
	}

	private function renderEditAdmissionScreen(array $parameters): HttpResponse
	{
		$response = new HttpResponse();
		$response->addHeader('Cache-Control', 'no-store');
		$response->setContent((string)$GLOBALS['APPLICATION']->includeComponent(
			'bitrix:ui.sidepanel.wrapper',
			'',
			[
				'RETURN_CONTENT' => true,
				'POPUP_COMPONENT_NAME' => 'bitrix:disk.file.editor-vibeoffice',
				'POPUP_COMPONENT_TEMPLATE_NAME' => '',
				'POPUP_COMPONENT_PARAMS' => $parameters,
				'PLAIN_VIEW' => true,
				'IFRAME_MODE' => true,
				'PREVENT_LOADING_WITHOUT_IFRAME' => false,
				'USE_PADDING' => false,
			],
		));

		return $response;
	}

	private function connectingResponse(
		?Disk\File $file,
		?Disk\Version $version,
		?Disk\AttachedObject $attachedObject,
	): HttpResponse
	{
		self::markOpenObservationFailure($this->openObservationScope, 'vibeoffice_connecting');
		$response = new HttpResponse();
		$response->setContent(ConnectingScreen::render($file, $version, $attachedObject));

		return $response;
	}

	public function showNotFoundPageAction(): HttpResponse
	{
		if ($this->observedLoadAction)
		{
			self::markOpenObservationFailure($this->openObservationScope, 'open_load_refused');
		}
		/** @see \DiskFileEditorVibeofficeController::showNotFoundAction() */
		$params = [
			'c' => 'bitrix:disk.file.editor-vibeoffice',
			'mode' => Router::COMPONENT_MODE_AJAX,
		];
		$traceToken = DiagnosticContext::signOpenErrorTrace(
			$this->openObservationScope?->protocolContext->getTraceId(),
			(int)($this->getCurrentUser()?->getId() ?? 0),
		);
		if ($traceToken !== null)
		{
			$params[DiagnosticContext::OPEN_ERROR_TRACE_PARAMETER] = $traceToken;
		}

		return $this->redirectTo(UrlManager::getInstance()->create('showNotFound', $params));
	}

	/**
	 * Redirects into the vibeoffice editor shell-component (frontend), carrying the
	 * session id/hash exactly as OnlyOffice redirects to its own shell.
	 */
	protected function redirectToShell(DocumentSession $documentSession, ?string $restrictionOutcome = null): HttpResponse
	{
		if ($this->trustedOpening !== [] && $this->requestedOpenMode !== null)
		{
			$this->trustedOpening['requestedMode'] = $this->requestedOpenMode;
		}
		$budgetToken = $this->issueShellOpeningBudgetToken($documentSession);
		$pullRetryMark = Document\Vibeoffice\PullRetryMark::fromRequest($this->getRequest());
		/** @see \DiskFileEditorVibeofficeController::getSliderContentAction */
		$link = UrlManager::getInstance()->create('getSliderContent', [
			'c' => 'bitrix:disk.file.editor-vibeoffice',
			'mode' => Router::COMPONENT_MODE_AJAX,
			'documentSessionId' => $documentSession->getId(),
			'documentSessionHash' => $documentSession->getExternalHash(),
			'restrictionOutcome' => $restrictionOutcome,
			Document\Vibeoffice\OpeningBudgetToken::QUERY_PARAMETER => $budgetToken,
			'openingContext' => $this->trustedOpening === [] ? null : Document\Vibeoffice\RestartTarget::sign(
				$this->trustedOpening,
				(int)$this->getCurrentUser()->getId(),
			),
			Document\Vibeoffice\PullRetryMark::QUERY_PARAMETER => $pullRetryMark,
		]);

		return $this->redirectTo($link);
	}

	private function issueShellOpeningBudgetToken(DocumentSession $documentSession): ?string
	{
		$operation = Document\Vibeoffice\OpeningOperation::fromTrustedOpening($this->trustedOpening);
		if ($this->openingBudget === null && $operation === null)
		{
			return null;
		}

		return (new Document\Vibeoffice\OpeningBudgetToken())->issue(
			$this->openingBudget,
			Document\Vibeoffice\OpeningBudgetToken::shellScope(
				(int)$documentSession->getId(),
				(int)$this->getCurrentUser()->getId(),
			),
			$operation,
		);
	}

	/**
	 * Builds an absolute, host-signed egress URL for the source/version content. The
	 * signature/TTL ensure only the platform (which receives it via `document.url`)
	 * can pull it; see {@see EgressUrlSignatureCheck}.
	 */
	protected function buildSignedEgressUrl(string $documentSessionHash, ?int $versionId = null, ?string $sourceVersion = null): string
	{
		$params = [
			'documentSessionHash' => $documentSessionHash,
		];
		if ($versionId !== null)
		{
			$params['versionId'] = $versionId;
		}

		$absoluteUrl = Document\Vibeoffice\PortalHostUrl::getCurrent()
			. UrlManager::getInstance()->createByController($this, 'egressDocument', $params)
		;

		return EgressUrlSignatureCheck::buildSignedUrl(
			$absoluteUrl,
			(string)$this->getConfiguration()->getApiSecret(),
			$documentSessionHash,
			self::EGRESS_URL_TTL,
			$versionId,
			$sourceVersion,
		);
	}

	/**
	 * Resolves the session manager for vibeoffice sessions (P4.T1).
	 *
	 * Sessions are written/looked up in the shared `b_disk_document_session` table with
	 * SERVICE='vibeoffice' through the dedicated subclass.
	 */
	private function replaceExpiredOpenSession(DocumentSession $session): ?DocumentSession
	{
		if (
			(int)$session->getExternalLinkId() !== 0
			|| !$session->belongsToUser((int)User::resolveUserId($this->getCurrentUser()))
		)
		{
			return null;
		}

		return $this->getSessionManager()->forkExpiredOpenSession($session);
	}

	protected function getSessionManager(): Document\Vibeoffice\DocumentSessionManager
	{
		return (new Document\Vibeoffice\DocumentSessionManager())
			->setShortLinkOpening($this->shortLinkOpening, 'edit')
		;
	}

	protected function getProtocolClient(): ProtocolClientInterface
	{
		return ProtocolClientFactory::create($this->openObservationScope?->protocolContext);
	}

	protected function getConfiguration(): Document\Vibeoffice\Configuration
	{
		return ServiceLocator::getInstance()->get('disk.vibeofficeConfiguration');
	}

	/**
	 * Whether an open-conflict for an edit session should fall back to a view session.
	 *
	 * The verdict is taken by the platform code, not by the HTTP status: `doc_full` is the only
	 * refusal a view session is a meaningful answer to. A temporary refusal never downgrades, not
	 * even once the retries are spent: a view opens through the very same `open` call and would hit
	 * the same refusal, while the session type would already be changed irreversibly. An unknown
	 * `409` (a body-less answer among them) counts as temporary for the same reason. A `403 no_grant`
	 * is NOT downgraded either: it surfaces as ERR-NO-GRANT so the frontend can decide.
	 *
	 * Called once the retry cycle is over; the errors are already mapped by {@see mapOpenErrors()},
	 * so the platform code lives in the error custom data.
	 */
	private function shouldDowngradeToView(Result $openResult): bool
	{
		foreach ($openResult->getErrors() as $error)
		{
			if (!$error instanceof Error)
			{
				continue;
			}

			if ($this->splitErrorCode($error)[1] === 'doc_full')
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Centralised mapping of platform `open` conflicts into the stable BRIEF
	 * ERR-001..009 codes the frontend relies on, while preserving the concrete
	 * platform code (`doc_full`/`no_grant`/`pull_failed`/…) and the HTTP status in
	 * the error custom data so nothing is lost for diagnostics/logging.
	 *
	 * The protocol-client reports the status, the platform code and the retry delay
	 * in the error custom data (DTO-OPENERR); we re-key by HTTP status and carry all
	 * three along, so the retry policy works with the already mapped error.
	 *
	 * The temporary class comes from {@see OpenRetryPolicy}: a code the cycle repeats is a code the
	 * "still saving" screen is chosen by, whatever HTTP status the platform sends it with. The
	 * temporary refusals of the host half of the path ({@see self::TEMPORARY_HOST_CODES}) are read the
	 * same way: they carry no HTTP status, and the document they name is busy just as literally.
	 *
	 * @param Error[] $errors
	 *
	 * @return Error[]
	 */
	private function mapOpenErrors(array $errors): array
	{
		$mapped = [];
		foreach ($errors as $error)
		{
			if (!$error instanceof Error)
			{
				$mapped[] = $error;

				continue;
			}

			[$httpStatus, $platformCode] = $this->splitErrorCode($error);
			if ($httpStatus === null)
			{
				if ($error->getCode() === 'vibeoffice_transport_unknown')
				{
					self::markOpenObservationFailure(
						$this->openObservationScope,
						'vibeoffice_transport_unknown',
						true,
					);
				}
				$hostData = ['hostCode' => $error->getCode()];
				$errorData = $error->getCustomData();
				if ($error->getCode() === 'open_recovery_pending' && is_array($errorData))
				{
					$hostData += array_intersect_key($errorData,
						array_flip(['recoveryId', 'retryAfter', 'remainingMs', 'resolveCalls']));
				}
				if (is_array($errorData) && is_bool($errorData['responseVerified'] ?? null))
				{
					$hostData['responseVerified'] = $errorData['responseVerified'];
				}
				// A refusal of the host itself (no HTTP status): temporary ones join the platform ones on
				// the screen of the branch of saving, the rest are kept as they are.
				$mapped[] = in_array($error->getCode(), self::TEMPORARY_HOST_CODES, true)
					? new Error($error->getMessage(), OpenFailureCode::InProgress->value, $hostData)
					: $error;

				continue;
			}

			$errorData = $error->getCustomData();
			$responseVerified = !is_array($errorData) || ($errorData['responseVerified'] ?? true) !== false;
			$platformReason = null;
			if (
				is_array($errorData)
				&& ($errorData['responseVerified'] ?? null) === true
				&& ($errorData['httpStatus'] ?? null) === 422
				&& ($errorData['platformCode'] ?? null) === 'unsupported_filetype'
				&& ($errorData['platformReason'] ?? null) === 'filetype_mismatch'
			)
			{
				$platformReason = 'filetype_mismatch';
			}
			$errCode = OpenFailureCode::fromPlatform($httpStatus, $platformCode, $responseVerified, $platformReason)->value;

			$mappedData = [
				'responseVerified' => $responseVerified,
				'httpStatus' => $httpStatus,
				'platformCode' => $platformCode,
				'retryAfter' => $this->extractRetryAfter($error),
			];
			if ($platformReason !== null)
			{
				$mappedData['platformReason'] = $platformReason;
			}

			$mapped[] = new Error($error->getMessage(), $errCode, $mappedData);
		}

		return $mapped;
	}

	/**
	 * The errors of the open as the shell of the component reads them: mapped onto the stable `ERR-*`
	 * codes it picks the screen by, whichever half of the path - the platform or the host - refused.
	 *
	 * @param Error[] $errors
	 */
	private function addOpenErrors(array $errors): void
	{
		$this->addErrors($this->mapOpenErrors($errors));
	}

	/**
	 * Splits a protocol-client open-error into [httpStatus, platformCode].
	 *
	 * The structured DTO-OPENERR custom data is the source of truth. Producers that
	 * do not fill it in yet fall back to the legacy pair: the HTTP status from
	 * Error::getCode() and the platform code parsed out of the trailing
	 * `Code: <code>.` suffix of the message.
	 *
	 * @return array{0: int|null, 1: string|null}
	 */
	private function splitErrorCode(Error $error): array
	{
		$customData = $error->getCustomData();
		if (is_array($customData) && isset($customData['httpStatus']))
		{
			$platformCode = $customData['platformCode'] ?? null;

			return [
				$this->normalizeHttpStatus($customData['httpStatus']),
				is_string($platformCode) && $platformCode !== '' ? $platformCode : null,
			];
		}

		$platformCode = null;
		if (preg_match('/Code:\s*([a-z0-9_]+)\.?\s*$/i', $error->getMessage(), $matches))
		{
			$platformCode = $matches[1];
		}

		return [$this->normalizeHttpStatus($error->getCode()), $platformCode];
	}

	private function normalizeHttpStatus(mixed $rawStatus): ?int
	{
		if (!is_numeric($rawStatus))
		{
			return null;
		}

		$status = (int)$rawStatus;

		return $status >= 100 && $status <= 599 ? $status : null;
	}

	/**
	 * Retry delay the platform asked for, as reported by the protocol client in the
	 * DTO-OPENERR custom data.
	 */
	private function extractRetryAfter(Error $error): ?int
	{
		$customData = $error->getCustomData();
		$retryAfter = is_array($customData) ? ($customData['retryAfter'] ?? null) : null;

		return is_int($retryAfter) && $retryAfter > 0 ? $retryAfter : null;
	}
}
