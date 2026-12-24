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
use Bitrix\Disk\Document\Vibeoffice\Open\EditorPresentation;
use Bitrix\Disk\Document\Vibeoffice\Open\EntryAdmission;
use Bitrix\Disk\Document\Vibeoffice\Open\OpenAttempt;
use Bitrix\Disk\Document\Vibeoffice\Open\OpenReason;
use Bitrix\Disk\Document\Vibeoffice\Open\OpenReasonTable;
use Bitrix\Disk\Document\Vibeoffice\Open\OpenSignal;
use Bitrix\Disk\Document\Vibeoffice\Open\RecoverySuccessor;
use Bitrix\Disk\Document\Vibeoffice\Open\ReplacementAdmission;
use Bitrix\Disk\Document\Vibeoffice\Open\StageReadmission;
use Bitrix\Disk\Document\Vibeoffice\Open\OpenAnswer;
use Bitrix\Disk\Document\Vibeoffice\Open\OpenCause;
use Bitrix\Disk\Document\Vibeoffice\Open\OpenDefect;
use Bitrix\Disk\Document\Vibeoffice\Open\OpenOperationToken;
use Bitrix\Disk\Document\Vibeoffice\Open\OpenOutcome;
use Bitrix\Disk\Document\Vibeoffice\Open\StubKind;
use Bitrix\Disk\Document\Vibeoffice\OpenFailureCode;
use Bitrix\Disk\Document\Vibeoffice\OpenAttemptState;
use Bitrix\Disk\Document\Vibeoffice\OpenRoutePolicy;
use Bitrix\Disk\Document\Vibeoffice\OpenSendRight;
use Bitrix\Disk\Document\Vibeoffice\PortalReadiness;
use Bitrix\Disk\Document\Vibeoffice\SessionRegistry;
use Bitrix\Disk\Document\Vibeoffice\SharedOpenRequest;
use Bitrix\Disk\Document\Vibeoffice\TerminalSessionFinalizer;
use Bitrix\Disk\Document\Vibeoffice\TerminalSessionFinalizerInterface;
use Bitrix\Disk\Document\Vibeoffice\Webhook\DeliveryFailure;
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
use Bitrix\Main\Result;
use Bitrix\Main\Response as MainResponse;
use Bitrix\Main\UuidGenerator;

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

	/** Value of `editor.ui.shell` of the open-body: the VibeOffice design of the DS image. */
	private const EDITOR_UI_SHELL = 'vibeoffice';

	private ?\stdClass $openObservationScope = null;
	private bool $ownsEngineOpenObservationScope = false;
	private bool $observedLoadAction = false;
	private bool $openLoadActionStarted = false;
	private ?\stdClass $webhookObservationScope = null;
	private ?Document\Vibeoffice\Logging\WebhookRefusalLogLimiter $webhookRefusalLogLimiter = null;
	private ?UnifiedLinkAccessLevel $unifiedLinkAccessLevel = null;
	/**
	 * The checked source of a short opening, handed in by the server render of the editor for one config of the
	 * unified link: never a parameter of an action, since that config is open to AJAX as well.
	 */
	private ?ShortLinkOpening $shortLinkOpening = null;
	private ?ExternalLink $classicLinkSource = null;




	public static function createOpenObservationScope(string $owner, ?string $traceId = null): \stdClass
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
		$scope->protocolContext = new ProtocolCallContext($traceId === null ? null : static fn(): string => $traceId);
		$scope->protocolContext->beginOperation('open');

		return $scope;
	}

	public static function createOpenOperationObservationScope(
		OpenOperationToken $token,
		OpenCause $cause,
		string $requestedMode,
		?string $endedCause = null,
		?string $previousTraceId = null,
	): \stdClass
	{
		$scope = self::createOpenObservationScope('direct', $token->traceId());
		$scope->operationCause = $cause;
		$scope->configurationRequested = true;
		$scope->requestedMode = $requestedMode;
		$scope->endedCause = $endedCause;
		$scope->previousTraceId = $previousTraceId;

		return $scope;
	}

	public function setOpenObservationScope(\stdClass $scope): void
	{
		$this->openObservationScope = $scope;
		$this->ownsEngineOpenObservationScope = false;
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
			isset($scope->operationCause)
			|| $stage === OpenRefusalReason::RESPONSE_FINALIZATION_STAGE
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

	public static function finishOpenObservationScope(\stdClass $scope, ?OpenAnswer $answer = null): void
	{
		if ($scope->emitted)
		{
			return;
		}
		$scope->emitted = true;
		$traceId = $scope->protocolContext->getTraceId();
		$scope->protocolContext->endOperation();
		$isOperation = isset($scope->operationCause);
		if ($isOperation && ($answer === null || $answer->outcome === OpenOutcome::Wait))
		{
			return;
		}

		$session = $answer?->session ?? $scope->documentSession;
		$documentCorrelationId = null;
		try
		{
			if ($session instanceof DocumentSession)
			{
				$documentCorrelationId = DiagnosticContext::documentCorrelationId(
					HostDocumentKey::resolve($session),
				);
			}
		}
		catch (\Throwable)
		{
			// An unavailable document scope must not mask the open result.
		}
		if ($isOperation)
		{
			self::logOpenOperationSummary($scope, $answer, $session, $documentCorrelationId);

			return;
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

	private static function logOpenOperationSummary(
		\stdClass $scope,
		OpenAnswer $answer,
		?DocumentSession $session,
		?string $documentCorrelationId,
	): void
	{
		$decision = $answer->decision;
		$defect = $decision?->defect ?? ($answer->token->hasDeferredRecord()
			? OpenDefect::DeferredRecord : null);
		$level = match (true)
		{
			$defect !== null, $decision?->stubKind === StubKind::Outage => 'error',
			$answer->outcome === OpenOutcome::Stub => 'warning',
			default => 'info',
		};

		// A replay after a lost HTTP response can emit another summary with the same trace ID.
		LoggerProvider::get(self::OPEN_LOGGER_ID)->log($level, 'vibeoffice open', [
			'result' => $answer->outcome->value,
			'code' => $decision?->reason->value,
			'stub_kind' => $decision?->stubKind?->value,
			'defect' => $defect?->value,
			'view_kind' => $answer->viewKind(),
			'cause' => $scope->operationCause->value,
			'ended_cause' => $scope->endedCause,
			'requested_mode' => $scope->requestedMode,
			'effective_mode' => $answer->editorMode(),
			'document_session_id' => $session === null ? null : (int)$session->getId(),
			'replaced_session_id' => $scope->replacedSessionId,
			'session_id' => $scope->platformSessionId,
			'report_attempt_id' => $scope->diagnosticContext['report_attempt_id'] ?? null,
			'attempt_id_source' => $scope->diagnosticContext['attempt_id_source'] ?? null,
			'trace_id' => $answer->token->traceId(),
			'previous_trace_id' => $scope->previousTraceId,
			'document_correlation_id' => $documentCorrelationId,
			'duration_ms' => max(0, (int)((hrtime(true) - $scope->startedAt) / 1_000_000)),
			'loading_ms' => $answer->token->operation()->ageMs(),
			'waits' => $answer->token->waits(),
		] + ($scope->openRefusal ?? []));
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
			'openDocument', 'openDocumentForUnifiedLink', 'openDocumentForExternalLink',
		], true);
	}

	private function observedOpenErrorCode(string $fallback): string
	{
		$code = $this->safeOpenErrorCode($this->getErrors());

		return $code === 'open_failed' ? $fallback : $code;
	}

	protected function processBeforeAction(Action $action)
	{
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
			elseif ($this->observedLoadAction)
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
			'deliveryReason' => null,
			'redelivery' => false,
			'failureFields' => [],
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
			'delivery_reason' => $scope->deliveryReason ?? null,
			'source' => $scope->source ?? null,
			'httpStatus' => $status,
			'duration_ms' => max(0, (int)((hrtime(true) - $scope->startedAt) / 1_000_000)),
		] + (($scope->redelivery ?? false) ? ['redelivery' => true] : []) + ($scope->failureFields ?? []));
		$this->webhookObservationScope = null;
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
					$session = DocumentSession::load(DocumentSession::narrowFilterToRequestedId([
						'=EXTERNAL_HASH' => $documentSessionHash,
						'=SERVICE' => Models\DocumentService::Vibeoffice->value,
					], $documentSessionId));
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
		$openContentTypes = [ContentType::JSON, 'application/x-www-form-urlencoded', 'multipart/form-data'];

		return [
			'loadDocumentEditor' => [
				'-prefilters' => [Csrf::class, Document\Vibeoffice\Filters\VibeofficeEnabled::class],
			],
			'loadDocumentEditorByViewSession' => [
				'-prefilters' => [Document\Vibeoffice\Filters\VibeofficeEnabled::class],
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
				'-prefilters' => [Csrf::class, Document\Vibeoffice\Filters\VibeofficeEnabled::class],
			],
			'showEditorUnavailable' => [
				'-prefilters' => [Csrf::class, Document\Vibeoffice\Filters\VibeofficeEnabled::class],
				'+prefilters' => [new HttpMethod([HttpMethod::METHOD_GET])],
			],
			'loadCreateDocumentEditor' => [
				'-prefilters' => [Document\Vibeoffice\Filters\VibeofficeEnabled::class],
				'+prefilters' => [new HttpMethod([HttpMethod::METHOD_POST])],
			],
			'createDocument' => [
				'-prefilters' => [Document\Vibeoffice\Filters\VibeofficeEnabled::class],
				'+prefilters' => [new HttpMethod([HttpMethod::METHOD_POST])],
			],
			'openDocument' => [
				'-prefilters' => [Document\Vibeoffice\Filters\VibeofficeEnabled::class],
				'+prefilters' => [new HttpMethod([HttpMethod::METHOD_POST]), new ContentType($openContentTypes)],
			],
			'openDocumentForUnifiedLink' => [
				'-prefilters' => [Document\Vibeoffice\Filters\VibeofficeEnabled::class],
				'+prefilters' => [new HttpMethod([HttpMethod::METHOD_POST]), new ContentType($openContentTypes)],
			],
			'openDocumentForExternalLink' => [
				'prefilters' => [new HttpMethod([HttpMethod::METHOD_POST]), new Csrf(false), new ContentType($openContentTypes)],
			],
			'checkEditAvailability' => [
				'-prefilters' => [Document\Vibeoffice\Filters\VibeofficeEnabled::class],
				'+prefilters' => [new HttpMethod([HttpMethod::METHOD_POST]), new ContentType($openContentTypes)],
			],
			'checkEditAvailabilityForUnifiedLink' => [
				'-prefilters' => [Document\Vibeoffice\Filters\VibeofficeEnabled::class],
				'+prefilters' => [new HttpMethod([HttpMethod::METHOD_POST]), new ContentType($openContentTypes)],
			],
			'checkEditAvailabilityForExternalLink' => [
				'prefilters' => [new HttpMethod([HttpMethod::METHOD_POST]), new Csrf(false), new ContentType($openContentTypes)],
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

	public function openDocumentAction(
		int $documentSessionId,
		string $documentSessionHash,
		array $entry,
		string $requestedMode = 'edit',
		string $cause = 'initial',
		?string $endedCause = null,
		?string $operationToken = null,
		?string $previousTraceId = null,
		?string $endedEditorKey = null,
		int $editorMode = Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL,
	): array
	{
		return $this->runOpenOperation(
			'internal', $documentSessionId, $documentSessionHash, $entry, $requestedMode, $cause,
			$endedCause, $operationToken, $previousTraceId, $endedEditorKey, $editorMode,
		);
	}

	public function openDocumentForUnifiedLinkAction(
		int $documentSessionId,
		string $documentSessionHash,
		array $entry,
		string $requestedMode = 'edit',
		string $cause = 'initial',
		?string $endedCause = null,
		?string $operationToken = null,
		?string $previousTraceId = null,
		?string $endedEditorKey = null,
		int $editorMode = Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL,
	): array
	{
		return $this->runOpenOperation(
			'unified', $documentSessionId, $documentSessionHash, $entry, $requestedMode, $cause,
			$endedCause, $operationToken, $previousTraceId, $endedEditorKey, $editorMode,
		);
	}

	public function openDocumentForExternalLinkAction(
		int $documentSessionId,
		string $documentSessionHash,
		array $entry,
		string $requestedMode = 'edit',
		string $cause = 'initial',
		?string $endedCause = null,
		?string $operationToken = null,
		?string $previousTraceId = null,
		?string $endedEditorKey = null,
		int $editorMode = Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL,
		?string $pageDownloadProof = null,
	): array
	{
		return $this->runOpenOperation(
			'external', $documentSessionId, $documentSessionHash, $entry, $requestedMode, $cause,
			$endedCause, $operationToken, $previousTraceId, $endedEditorKey, $editorMode, $pageDownloadProof,
		);
	}

	public function checkEditAvailabilityAction(int $documentSessionId, string $documentSessionHash, array $entry): ?array
	{
		return $this->editAvailability('internal', $documentSessionId, $documentSessionHash, $entry);
	}

	public function checkEditAvailabilityForUnifiedLinkAction(int $documentSessionId, string $documentSessionHash, array $entry): ?array
	{
		return $this->editAvailability('unified', $documentSessionId, $documentSessionHash, $entry);
	}

	public function checkEditAvailabilityForExternalLinkAction(int $documentSessionId, string $documentSessionHash, array $entry): ?array
	{
		return $this->editAvailability('external', $documentSessionId, $documentSessionHash, $entry);
	}

	private function editAvailability(string $channel, int $id, string $hash, array $source): ?array
	{
		$stop = ['editable' => false, 'retryAfterMs' => null];
		$retry = ['editable' => false, 'retryAfterMs' => 30000];
		$user = $this->getCurrentUser();
		if (!Document\Vibeoffice\VibeofficeHandler::isEnabled() || (int)$user?->getId() <= 0 || $id <= 0)
		{
			return $stop;
		}
		$entry = EntryAdmission::resolve($channel, $source, $user, readOnly: true);
		$session = $entry?->grantedViewer($id, $hash);
		if ($session === null)
		{
			return $stop;
		}
		if (($entry->viewReason !== null && $entry->viewReason !== OpenReason::ObjectLocked)
			|| !$entry->verifyEditAccess()->isSuccess())
		{
			return $stop;
		}
		if ($entry->viewReason === OpenReason::ObjectLocked)
		{
			return $retry;
		}
		$file = $entry->file->getRealObject();
		if (!$file instanceof Disk\File || $file->isDeleted())
		{
			return $stop;
		}
		$key = (new Document\Vibeoffice\DocumentStateRepository())->editAvailabilityKeyForView($session, $file);
		if ($key === null)
		{
			return $retry;
		}
		$client = $this->getProtocolClient();
		$result = $client instanceof Document\Vibeoffice\Clients\EditAvailabilityClientInterface
			? $client->editAvailability($key) : null;
		if ($result?->isSuccess())
		{
			$data = $result->getData();
			return ['editable' => $data['editable'], 'retryAfterMs' => ($data['editable'] ? 30 : $data['retry_after_s']) * 1000];
		}
		$error = $result ? ($result->getErrors()[0] ?? null) : null;
		$meta = $error?->getCustomData();
		if (($meta['responseVerified'] ?? null) === true)
		{
			if (($meta['httpStatus'] ?? null) === 404)
			{
				return $stop;
			}
			if (($meta['httpStatus'] ?? null) === 410 && ($meta['platformCode'] ?? null) === 'document_key_retired')
			{
				return $retry;
			}
		}
		$this->addError(new Error('vibeoffice_edit_availability_failed', 'vibeoffice_edit_availability_failed'));
		return null;
	}

	private function runOpenOperation(
		string $channel, int $sessionId, string $hash, array $parameters, string $mode, string $cause,
		?string $endedCause, ?string $signedToken, ?string $previousTraceId, ?string $endedEditorKey, int $editorMode,
		?string $pageDownloadProof = null,
	): array
	{
		$user = $this->getCurrentUser();
		$userId = (int)$user?->getId();
		$entry = EntryAdmission::resolve($channel, $parameters, $user);
		$objectId = (int)$entry?->file->getRealObjectId();
		$token = OpenOperationToken::restore($signedToken, $userId, $objectId)
			?? OpenOperationToken::start($userId, $objectId, bin2hex(random_bytes(16)));
		$operationCause = OpenCause::tryFrom($cause);
		$valid = $entry !== null && $operationCause !== null && in_array($mode, ['edit', 'view'], true);
		$operationCause ??= OpenCause::Initial;
		$mode = $mode === 'edit' ? 'edit' : 'view';
		$scope = self::createOpenOperationObservationScope($token, $operationCause, $mode, $endedCause, $previousTraceId);
		$this->setOpenObservationScope($scope);
		$answer = null;
		try
		{
			$session = null;
			$failingEditor = $operationCause->isEditorUnavailable($endedCause);
			if ($valid && !$failingEditor)
			{
				$resolved = $entry->currentSession($sessionId, $hash, startEditing: $operationCause === OpenCause::StartEdit);
				$valid = $resolved->isSuccess();
				$session = $resolved->getData()['session'] ?? null;
			}
			$readiness = match (true)
			{
				!$valid, $failingEditor => null,
				!Document\Vibeoffice\VibeofficeHandler::isEnabled() => OpenReason::FeatureDisabled,
				PortalReadiness::isConnecting() => OpenReason::PortalConnecting,
				$this->isContentTooLarge($entry->version ?? $entry->file->getRealObject()) => OpenReason::FileTooLarge,
				default => null,
			};
			$reopensEnded = in_array(
				$operationCause, [OpenCause::SessionEnded, OpenCause::ReopenLoop, OpenCause::EditorNotice], true,
			);
			$current = $reopensEnded ? null : $session;
			// Without an operation token, a repeat whose answer was lost is known by the ended session it replaces.
			$predecessor = $reopensEnded && $sessionId > 0 ? $sessionId . ':' . $hash : null;
			$drainQueued = false;
			$operation = new Document\Vibeoffice\Open\OpenOperation(
				fn(
					string $mode,
					string $key,
					?int $id,
					Document\Vibeoffice\OpeningBudget $budget,
					bool $fresh,
					?string $previous,
					bool $spent,
					?int $previousSessionId,
					bool $fromReleasedEdit,
				) => $this->admitOperationSession(
					$entry, $fresh ? null : $current, $mode, $key, $id, $budget,
					$token->traceId(), $previous, $spent, $predecessor, $previousSessionId,
					fromReleasedEdit: $fromReleasedEdit,
				),
				function ($selected, $key, $id, $ended, $budget) use ($entry, $editorMode, $operationCause, $session, $pageDownloadProof, &$drainQueued) {
					if (!$drainQueued)
					{
						// A locally admitted session may need draining even when its platform reply is lost.
						Application::getInstance()->addBackgroundJob([Document\Vibeoffice\DrainService::class, 'register']);
						$drainQueued = true;
					}
					$attempt = $this->openOperationAttempt($entry, $selected, $key, $id, $ended, $budget, $editorMode, $pageDownloadProof);
					if ($selected->isEdit() && $attempt->signal?->hostReason === OpenReason::AccessDenied)
					{
						$currentEntry = $entry->refresh();
						if ($currentEntry !== null && ($operationCause !== OpenCause::StartEdit
							|| ($session !== null && $currentEntry->canKeepDisplayedView($session))))
						{
							$reason = $currentEntry->viewReason ?? ($currentEntry->verifyEditAccess()->getErrorCollection()
								->getErrorByCode('vibeoffice_access_denied') !== null
								? OpenReason::EditNotAllowed : null);
							if ($reason !== null)
							{
								return OpenAttempt::refused(OpenSignal::host($reason), $attempt->hostOpenId);
							}
						}
					}
					return $attempt;
				},
				function (DocumentSession $main, Document\Vibeoffice\OpeningBudget $budget, Document\Vibeoffice\OpeningOperation $opening): void {
					$file = $main->getFile();
					if ($file)
					{
						(new Document\Vibeoffice\SavedContentSynchronizer($this->getProtocolClient()))
							->synchronize($file, $budget, false, $opening);
					}
				},
				static fn($decision, $trace) => Document\Vibeoffice\Open\StubRenderer::forEntry(
					$decision->stubKind, $decision->reason, $entry, $trace, $pageDownloadProof,
				),
				$this->getConfiguration()->getOpenBudgetSeconds() * 1000,
				function ($selected, $id, $signal, $budget, $replacementKey) use (
					$entry, $token, $session, $predecessor,
				): bool {
					if ($replacementKey !== null)
					{
						// Commit the unique successor before the finalizer can delete the last evidence of A.
						$next = $this->admitOperationSession(
							$entry, null, $selected->isEdit() ? 'edit' : 'view', $replacementKey, null, $budget,
							$token->traceId(), $id, true, $predecessor, (int)$selected->getId(),
						);
						if (!$next instanceof DocumentSession)
						{
							return false;
						}
					}

					return $this->releaseOperationRefusal($selected, $id, $signal, $budget, $session);
				},
				fn($selected, $id, $signal, $budget) => $this->recoverOperationSave($entry, $selected, $id, $signal, $budget),
				function ($displayed, $selected, $id, $budget) use ($entry): ?OpenSignal {
					$result = (new Document\Vibeoffice\DocumentStateRepository())->keepDisplayedView(
						$entry, $displayed, ['sessionId' => (int)$selected->getId(), 'openId' => $id], $budget,
					);

					return $result->isSuccess() ? null : $this->operationRegistrySignal($result);
				},
			);
			$answer = $operation->run(new Document\Vibeoffice\Open\OpenRequest(
				$token, $mode, $operationCause, $endedCause, $endedEditorKey, $session?->isView() ? $session : null,
				$valid ? null : OpenReason::AccessDenied, $readiness, $entry?->viewReason,
			));
			if ($scope->deferredRecord ?? false)
			{
				$answer = $answer->withDeferredRecord();
			}
			$result = $answer->toArray();
			if ($answer->session !== null)
			{
				$result['documentSession'] += EditorPresentation::sessionDetails($answer->session);
			}
			if (is_array($result['openConfig'] ?? null))
			{
				$scope->diagnosticContext = self::createEditorDiagnosticContext($result['openConfig']);
				$scope->diagnosticContextInitialized = true;
				$result['diagnosticContext'] = $scope->diagnosticContext;
			}
			return $result;
		}
		finally
		{
			self::finishOpenObservationScope($scope, $answer);
			$this->openObservationScope = null;
			$this->shortLinkOpening = null;
			$this->classicLinkSource = null;
			$this->unifiedLinkAccessLevel = null;
		}
	}

	private function releaseOperationRefusal(
		DocumentSession $session,
		string $id,
		OpenSignal $signal,
		Document\Vibeoffice\OpeningBudget $budget,
		?DocumentSession $current,
	): bool
	{
		$snapshot = Document\Vibeoffice\DocumentSessionManager::snapshotSession($session);
		$replacement = RecoverySuccessor::isReplacement($session->getExternalHash());
		$refusal = $replacement && $signal->responseVerified ? OpenReasonTable::classify($signal, true)->reason : null;
		$result = $this->beforeOpenDeadline(
			$budget,
			static fn(): Result => (new TerminalSessionFinalizer())->releaseRefusedCapacityAttempt(
				$snapshot + [
					'kind' => $session->isEdit() ? 'EDIT' : 'VIEW',
					'selection' => $session->isView() && (int)$session->getId() === (int)$current?->getId()
						? 'reused' : 'new',
					'refused' => true,
					'openToken' => $id,
					'preserveLocalSession' => $replacement,
					'replacementRefusal' => $refusal,
				],
			),
		);

		// A pending send with an unknown outcome retains its original carrier and debt.
		return $result->isSuccess();
	}

	private function recoverOperationSave(
		EntryAdmission $entry, DocumentSession $session, string $id, OpenSignal $signal,
		Document\Vibeoffice\OpeningBudget $budget,
	): ?OpenSignal
	{
		$client = $this->getProtocolClient();
		if (!$client instanceof Document\Vibeoffice\Clients\SaveRecoveryClientInterface || !$client->isTrustedTransport())
		{
			return null;
		}
		$validate = fn(): Result => $this->validateOperationAccess($entry, $session);
		if (!$validate()->isSuccess())
		{
			return OpenSignal::host(OpenReason::AccessDenied);
		}
		$registry = new SessionRegistry();
		$refused = $this->beforeOpenDeadline($budget, static fn(): Result => $registry->refuseOpen($id));
		if (!$refused->isSuccess() || ($refused->getData()['marked'] ?? false) !== true)
		{
			return null;
		}
		// A durable refusal may now be readmitted. Even a failed recovery cannot replay this reservation.
		$retired = $signal->platformCode === 'document_key_retired';
		$reason = $retired ? OpenReason::DocumentKeyRetired : OpenReason::SaveRecoveryPending;
		if ($budget->remainingMs() > 0)
		{
			try
			{
				$recovery = ServiceLocator::getInstance()->get(Document\Vibeoffice\SaveRecovery::class);
				$result = $recovery->tryRecover(
					$session, $client, $budget->deadlineForOpen(),
					static fn(): Result => $entry->matchesForSaveRecovery($session, $id)
						? new Result() : (new Result())->addError(new Error('Access denied.', 'open_access_revoked')),
					platformAlreadyRetired: $retired,
					openingDeadline: $budget->deadlineForOpen(),
				);
				$error = $result?->getErrors()[0] ?? null;
				if ($error !== null && in_array($error->getCode(), ['open_access_revoked', 'open_identity_mismatch'], true))
				{
					$reason = OpenReason::AccessDenied;
				}
			}
			catch (\Throwable)
			{
				// The refusal marker remains committed, with outstanding saves owned by their existing rows.
			}
		}
		return OpenSignal::host($reason);
	}

	private function validateOperationAccess(EntryAdmission $entry, DocumentSession $session): Result
	{
		return $entry->refresh()?->matches($session)
			? new Result() : (new Result())->addError(new Error('Access denied.', 'open_access_revoked'));
	}

	private function admitOperationSession(
		EntryAdmission $entry, ?DocumentSession $current, string $mode, string $key,
		?int $stageId, Document\Vibeoffice\OpeningBudget $budget, string $traceId, ?string $previous, bool $spent,
		?string $predecessor = null, ?int $previousSessionId = null,
		bool $fromReleasedEdit = false,
	): DocumentSession|OpenSignal|StageReadmission|ReplacementAdmission|null
	{
		$fresh = $entry->refresh();
		if ($fresh === null)
		{
			return OpenSignal::host(OpenReason::AccessDenied);
		}
		if ($mode === 'edit' && $fresh->viewReason !== null)
		{
			return $stageId === null ? OpenSignal::host($fresh->viewReason) : null;
		}
		$visitor = $previous === null ? null : $fresh->viewFingerprint();
		$predecessorId = $previousSessionId ?? $stageId;
		$recovery = $mode === 'edit' && $visitor !== null && $predecessorId !== null && $previous !== null
			? new RecoverySuccessor($traceId, $visitor, $key, $predecessorId, $previous, $spent) : null;
		$session = $stageId === null ? $current : DocumentSession::loadById($stageId);
		if ($session !== null && $session->isEdit() === ($mode === 'edit'))
		{
			if ($stageId !== null && $session->isEdit())
			{
				$disposition = $previous !== null ? $fresh->editingStage($session, $previous, $recovery) : null;
				if ($disposition !== null)
				{
					return $disposition;
				}
			}
			else
			{
				$vo = Document\Vibeoffice\DocumentSessionManager::extractVoMetadata($session);
				$token = OpenAttemptState::readLastToken($vo);
				$stopped = $session->isEdit() && $token !== null && ($vo['openAttempts'][$token]['stop'] ?? false) === true
					&& isset($vo['openRecovery'][$token]);
				$keyKind = $fresh->version !== null ? 'version' : $key;
				if (!$stopped && ($session->isEdit() || ($vo['viewKey'] ?? null) === $keyKind) && $fresh->matches($session))
				{
					return $session;
				}
			}
		}
		$successorHash = null;
		$replaceable = false;
		if ($previous !== null)
		{
			if ($visitor === null)
			{
				return OpenSignal::host(OpenReason::AccessDenied);
			}
			$signature = RecoverySuccessor::signature($traceId, $previous, $visitor, $mode, $key);
			$hash = hash('sha256', $signature);
			$retry = $mode === 'edit' ? RecoverySuccessor::retry($hash) : $hash;
			$replacement = hash('sha256', 'replacement|' . $signature);
			$recoveryReplacementHash = $recovery?->replacementHash
				?? ($mode === 'edit' ? RecoverySuccessor::replacement($traceId, $visitor, $key) : null);
			if ($predecessor !== null)
			{
				// A reopen has one replacement, which its repeat without the operation token can find.
				$reopen = hash('sha256', 'replacement|' . $this->reopenSignature($predecessor, $visitor, $mode, $key));
				$replacement = self::isReopenReplacementFor($fresh, $reopen, $previous) ? $reopen : $replacement;
			}
			if ($stageId !== null)
			{
				// A generic stale stage restarts the requested mode. Only a carrier deliberately selected
				// for this predecessor, visitor and phase can carry its replacement/recovery decision.
				return Document\Vibeoffice\SavedDownloadSynchronizer::readOnPrimary(static function () use (
					$fresh, $replacement, $hash, $retry, $recoveryReplacementHash, $stageId, $spent,
				) {
					if ($recoveryReplacementHash !== null)
					{
						$recovery = self::findReopenReplacement($fresh, $recoveryReplacementHash);
						if ($recovery !== null && ($spent || (int)$recovery->getId() >= $stageId))
						{
							return StageReadmission::Replacement;
						}
					}
					$successor = DocumentSession::load([
						'=OBJECT_ID' => $fresh->file->getRealObjectId(),
						'=SERVICE' => Models\DocumentService::Vibeoffice->value,
						'@EXTERNAL_HASH' => [$replacement, $hash, $retry],
					]);
					if ($successor === null || !$fresh->matches($successor))
					{
						return null;
					}
					return $successor->getExternalHash() === $replacement ? StageReadmission::Replacement : StageReadmission::Recovery;
				});
			}
			$successorHash = $spent ? $replacement : $retry;
		}
		elseif ($predecessor !== null && $stageId === null && ($visitor = $fresh->viewFingerprint()) !== null)
		{
			$signature = $this->reopenSignature($predecessor, $visitor, $mode, $key);
			$replacement = hash('sha256', 'replacement|' . $signature);
			$replaced = Document\Vibeoffice\SavedDownloadSynchronizer::readOnPrimary(
				static fn(): bool => self::findReopenReplacement($fresh, $replacement) !== null,
			);
			// The replacement of a sealed successor supersedes it.
			$successorHash = $replaced ? $replacement : hash('sha256', $signature);
			// A successor that ended before its answer arrived must not hold the reopen.
			$replaceable = true;
		}
		if ($stageId !== null)
		{
			return null;
		}
		$releasedEdit = $fromReleasedEdit && $previousSessionId !== null && $previous !== null
			? ['sessionId' => $previousSessionId, 'openId' => $previous] : null;
		$result = $mode === 'edit'
			? $fresh->admitEditing($budget, $successorHash, $replaceable, $recovery)
			: $fresh->admitViewing($key, $budget, $successorHash, $replaceable, $releasedEdit);
		if ($this->openObservationScope !== null && ($result->getData()['defect'] ?? null) === OpenDefect::DeferredRecord->value)
		{
			$this->openObservationScope->deferredRecord = true;
		}
		if (($released = $result->getData()['releasedReplacement'] ?? null) instanceof ReplacementAdmission)
		{
			return $released;
		}
		if (!$result->isSuccess())
		{
			return $this->operationRegistrySignal($result);
		}
		$session = $result->getData()['session'];

		return !$spent && $recovery !== null && RecoverySuccessor::isReplacement($session->getExternalHash())
			? new ReplacementAdmission($session) : $session;
	}

	private function reopenSignature(string $predecessor, string $visitor, string $mode, string $key): string
	{
		return (new \Bitrix\Main\Security\Sign\Signer())->getSignature(
			implode('|', [$predecessor, $visitor, $mode, $key]), 'disk_vibeoffice_reopen_successor_v1',
		);
	}

	private static function findReopenReplacement(EntryAdmission $entry, string $hash): ?DocumentSession
	{
		return DocumentSession::load([
			'=OBJECT_ID' => $entry->file->getRealObjectId(),
			'=SERVICE' => Models\DocumentService::Vibeoffice->value,
			'=EXTERNAL_HASH' => $hash,
		]);
	}

	/** The replacement of a reopen replaces a reservation of an earlier session, never its own or a later one. */
	private static function isReopenReplacementFor(EntryAdmission $entry, string $hash, string $previous): bool
	{
		return Document\Vibeoffice\SavedDownloadSynchronizer::readOnPrimary(
			static function () use ($entry, $hash, $previous): bool {
				$replacement = self::findReopenReplacement($entry, $hash);
				$replaced = $replacement === null ? false : Document\Vibeoffice\Models\PlatformSessionTable::query()
					->setSelect(['DOCUMENT_SESSION_ID'])->where('OPEN_TOKEN', $previous)->fetch();

				return !$replaced || (int)$replaced['DOCUMENT_SESSION_ID'] < (int)$replacement->getId();
			},
		);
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
			$this->webhookObservationScope->deliveryReason = $processor->getDeliveryReason();
			$this->webhookObservationScope->redelivery = $observation['redelivery'] ?? false;
			$this->webhookObservationScope->source = $processor->getSelectedSource()?->logKind();
		}
		if (!$result->isSuccess())
		{
			$errors = $result->getErrors();
			$this->webhookObservationScope->failureFields = $processor->getFailureObservation($result);
			if (
				$event === WebhookProcessor::EVENT_SAVED
				&& $supportsSavedApplyAck
				&& count($errors) === 1
				&& $errors[0]->getCode() === WebhookProcessor::ERROR_SAVED_FILE_IN_TRASH
			)
			{
				$response->setStatus('409 Conflict');
				$this->webhookObservationScope->result = 'deferred';
				$this->webhookObservationScope->code = WebhookProcessor::ERROR_SAVED_FILE_IN_TRASH;
				$this->webhookObservationScope->failureFields['failure_kind'] = 'after_event';
				$this->addErrors($errors);

				return null;
			}
			// Do NOT acknowledge: a bare error envelope keeps HTTP 200, which the platform
			// reads as accepted. Force a 4xx so the (idempotent) delivery is retried and the cloud
			// web server does not replace the JSON body with its 5xx page.
			$response->setStatus('409 Conflict');
			$this->addWebhookConflictErrors($errors);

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
				$this->webhookObservationScope->failureFields['stage'] = 'ledger';
				$this->addWebhookConflictErrors([
					new Error('Saved content is not committed.', 'vibeoffice_saved_not_applied'),
				]);

				return null;
			}
			if ($supportsSavedApplyAck)
			{
				return new Response\Json(['ack' => $ack]);
			}
		}

		return new Response\Json([]);
	}

	// Tabs opened before the staged OPEN flow still read the saved refusal before reopening.
	public function getSavedRefusalReasonAction(int $documentSessionId, string $documentSessionHash): ?array
	{
		$documentSession = $this->loadExactRefusalSession($documentSessionId, $documentSessionHash);
		$currentUserId = User::resolveUserId($this->getCurrentUser());
		if (!$documentSession || !$documentSession->isEdit() || !$currentUserId
			|| !$documentSession->belongsToUser($currentUserId)
			|| $documentSession->getExternalLinkId() || $documentSession->getContext()?->getExternalLinkId()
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
		if (!$documentSession?->isEdit() || !$this->canAccessExternalEditSession($documentSession))
		{
			return $this->showNotFoundConfig();
		}

		return ['reason' => DeliveryTable::findLatestSafeRefusalReason(HostDocumentKey::resolve($documentSession))];
	}

	private function canAccessExternalEditSession(DocumentSession $session): bool
	{
		$link = $session->getContext()?->getExternalLink();
		$file = $session->getFile();

		return $file && $link instanceof ExternalLink
			&& ($session->getExternalLinkId() === null || $session->getExternalLinkId() === (int)$link->getId())
			&& $link->allowEdit() && !$link->isExpired() && $this->canOpenExternalLinkByPortalPolicy($link)
			&& Document\Vibeoffice\DocumentStateRepository::externalLinkMatchesFile($link, $file, exactFolderChild: true)
			&& (!$link->hasPassword() || ServiceLocator::getInstance()->get(ExternalLinkPasswordService::class)->isConfirmed($link));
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

		if ($session->getExternalLinkId() !== null || $session->getContext()?->getExternalLinkId() !== null)
		{
			return $this->canAccessExternalEditSession($session);
		}

		return $this->canAccessSession($session) || $this->resolveUnifiedLinkAccessLevel($session)->canEdit();
	}

	public function confirmClosedOutcomeAction(): HttpResponse
	{
		$token = $this->getRequest()->getPost(Document\Vibeoffice\HistoricalEditConfirmation::TOKEN_FIELD);
		if (is_string($token))
		{
			$budget = new Document\Vibeoffice\OpeningBudget($this->getConfiguration()->getOpenBudgetSeconds() * 1000);
			$result = (new Document\Vibeoffice\HistoricalEditConfirmation())->confirm($token, $budget);
			if ($result->isSuccess())
			{
				$url = $this->historicalEditUrl($result->getData());
				if ($url !== null)
				{
					return $this->redirectTo($url);
				}
			}
		}

		return Document\Vibeoffice\Open\StubRenderer::historicalConfirmationFailure($result ?? null);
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
			$hash = $documentSession->getExternalHash();
			$documentSession = DocumentSession::loadById($documentSessionId);
			if ($documentSession?->getService() !== Models\DocumentService::Vibeoffice
				|| $hash === '' || !hash_equals($documentSession->getExternalHash(), $hash))
			{
				$documentSession = null;
			}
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

	/** @param Error[] $errors */
	private function addWebhookConflictErrors(array $errors): void
	{
		$scope = $this->webhookObservationScope;
		$scope->result = 'error';
		$failure = DeliveryFailure::fromErrors($errors);
		if ($failure !== null)
		{
			$error = $errors[0];
			$scope->code = (string)$error->getCode();
			$scope->failureFields['reason_code'] ??= $failure['reason'];
			$scope->failureFields['failure_kind'] = $failure['kind'];
			$data = $error->getCustomData();
			$data = is_array($data) ? $data : [];
			$data['deliveryFailure'] = $failure;
			$errors[0] = new Error($error->getLocalizableMessage() ?? $error->getMessage(), $error->getCode(), $data);
		}
		$this->addErrors($errors);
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
		if ($this->isDocumentCreationUnavailable())
		{
			return ['openUrl' => (string)$this->getActionUri('showEditorUnavailable')];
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
		if ($this->isDocumentCreationUnavailable())
		{
			return $this->showEditorUnavailableAction();
		}

		$newFile = $this->createDocument($typeFile, $targetFolder, $analytics);
		if (!$newFile)
		{
			return null;
		}

		return $this->loadDocumentEditorAction($newFile);
	}

	private function isDocumentCreationUnavailable(): bool
	{
		if (!Document\Vibeoffice\VibeofficeHandler::isEnabled())
		{
			return true;
		}
		if (PortalReadiness::isConnecting())
		{
			CloudAutoConnectJournal::requestImmediateAttempt();

			return true;
		}

		return false;
	}

	public function showEditorUnavailableAction(): HttpResponse
	{
		return $this->renderEditAdmissionScreen([
			'OPEN_SHELL' => Document\Vibeoffice\Open\EntryShell::forUnavailableCreation(),
		]);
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
		bool $requireAttachment = false,
		?int $objectId = null,
		?int $attachedObjectId = null,
		?int $versionId = null,
	): ?HttpResponse
	{
		if ($requireAttachment && (int)($attachedObjectId ?? $attachedObject?->getId()) <= 0)
		{
			return $this->showNotFoundPageAction();
		}

		return $this->renderInternalEntry([
			'objectId' => $objectId ?? $object?->getId(),
			'attachedObjectId' => $attachedObjectId ?? $attachedObject?->getId(),
			'versionId' => $versionId,
		], 'edit', $editorMode);
	}

	public function loadDocumentViewerAction(
		?Disk\File $object = null,
		?Disk\Version $version = null,
		?Disk\AttachedObject $attachedObject = null,
		int $editorMode = Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL,
		?int $objectId = null,
		?int $attachedObjectId = null,
		?int $versionId = null,
	): ?HttpResponse
	{
		if (
			($version === null && (int)$this->getRequest()->get('versionId') > 0)
			|| ($attachedObject === null && (int)$this->getRequest()->get('attachedObjectId') > 0)
		)
		{
			return $this->showNotFoundPageAction();
		}

		return $this->renderInternalEntry([
			'objectId' => $objectId ?? $object?->getId(),
			'attachedObjectId' => $attachedObjectId ?? $attachedObject?->getId(),
			'versionId' => $versionId ?? $version?->getId(),
		], 'view', $editorMode);
	}

	private function renderInternalEntry(array $entry, string $mode, int $editorMode): HttpResponse
	{
		// Preserve a named id even if the engine could not hydrate it. Admission must check the entire selection.
		$entry = array_filter($entry, static fn($id) => $id !== null);

		return $this->renderEditAdmissionScreen([
			'OPEN_SHELL' => new Document\Vibeoffice\Open\EntryShell('internal', $entry, $mode, editorMode: $editorMode),
		]);
	}

	public function loadDocumentEditorByViewSessionAction(Models\DocumentSession $documentSession): ?HttpResponse
	{
		$selection = OpenRoutePolicy::selectSession($documentSession);
		if (!$documentSession->isView() || !$documentSession->belongsToUser((int)$this->getCurrentUser()?->getId())
			|| $selection === null || !$selection['editable']
			|| !$documentSession->canTransformUserToEdit($this->getCurrentUser(), readOnly: true))
		{
			return Document\Vibeoffice\Open\SessionEntry::render(null);
		}
		return Document\Vibeoffice\Open\SessionEntry::render(Document\Vibeoffice\Open\SessionEntry::resolve(
			$documentSession, 'edit',
		));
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
			if (!$object || !$link || ($documentSession->getExternalLinkId() !== null && $documentSession->getExternalLinkId() !== (int)$link->getId())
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

	private function isSelectedContentTooLarge(DocumentSession $documentSession, Disk\File $file): bool
	{
		$version = $documentSession->getVersionId() > 0 ? $documentSession->getVersion() : null;
		return $this->isContentTooLarge($version ?? $file);
	}

	private function isContentTooLarge(Disk\File|Disk\Version|null $content): bool
	{
		$limit = $this->getConfiguration()->getMaxFileSize();
		return $content !== null && $limit > 0 && (int)$content->getSize() > $limit;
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

	public function openOperationAttempt(
		EntryAdmission $entry,
		DocumentSession $session,
		string $key,
		?string $expectedId,
		?string $endedEditorKey,
		Document\Vibeoffice\OpeningBudget $budget,
		int $editorMode = Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL,
		?string $pageDownloadProof = null,
	): OpenAttempt
	{
		$sentId = null;
		$platformResponded = false;
		try
		{
			if ($budget->remainingMs() <= 0)
			{
				return OpenAttempt::refused(OpenSignal::notSent());
			}
			$fresh = $entry->refresh();
			$vo = Document\Vibeoffice\DocumentSessionManager::extractVoMetadata($session);
			$keyKind = $session->isEdit() ? 'edit' : ($vo['viewKey'] ?? null);
			$file = $fresh?->file->getRealObject();
			if ($file instanceof Disk\File && (int)$file->getId() === (int)$session->getObjectId()
				&& !(new Document\Vibeoffice\DocumentStateRepository())->isCurrentGeneration($session, $file))
			{
				return OpenAttempt::refused(OpenSignal::host(OpenReason::SourceChanged));
			}
			if (!$file instanceof Disk\File || !$fresh->matches($session) || !in_array($key, ['edit', 'overflow'], true)
				|| ($keyKind === 'version' ? $key !== 'edit' : $keyKind !== $key)
				|| ($key === 'overflow' && $endedEditorKey !== null))
			{
				return OpenAttempt::refused(OpenSignal::host(OpenReason::AccessDenied));
			}
			if ($budget->remainingMs() <= 0)
			{
				return OpenAttempt::refused(OpenSignal::notSent());
			}
			if ($this->isSelectedContentTooLarge($session, $file))
			{
				return OpenAttempt::refused(OpenSignal::host(OpenReason::FileTooLarge));
			}
			if ($budget->remainingMs() <= 0)
			{
				return OpenAttempt::refused(OpenSignal::notSent());
			}
			$canDownload = $this->canDownloadOperationSource($fresh, $session);
			$body = $this->buildOpenBody($session, $file, true, $canDownload);
			if ($editorMode === Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_COMPACT)
			{
				$body['editor']['ui']['mode'] = 'compact';
			}
			$body['grant']['mode'] = $session->isEdit() ? 'edit' : 'view';
			if (SharedOpenRequest::isValidEndedEditorKey($endedEditorKey))
			{
				$body['ended_editor_key'] = $endedEditorKey;
			}
			if (!isset($body['document']['source_version']))
			{
				return OpenAttempt::refused(OpenSignal::host(OpenReason::SourceChanged));
			}
			$registry = new SessionRegistry(
				clientOriginProvider: new ConfiguredClientOriginProvider($this->getConfiguration()), viewEntry: $fresh,
			);
			$prepared = $this->beforeOpenDeadline($budget, static fn(): Result => $session->isView()
				? $registry->prepareViewOpen($session, $body, $expectedId) : $registry->prepareSharedOpen($session, $body));
			if (!$prepared->isSuccess())
			{
				return $this->refusedOpenAttempt($prepared, $expectedId);
			}
			$reservation = $prepared->getData();
			$snapshot = $reservation['body'];
			$token = $snapshot['host_open_id'];
			if ($expectedId !== null && $expectedId !== $token)
			{
				return OpenAttempt::refused(OpenSignal::host(OpenReason::AccessDenied));
			}
			if ($reservation['needsSourceAuthorization'])
			{
				$sourceVersion = $snapshot['document']['source_version'] ?? null;
				if (!is_string($sourceVersion) || preg_match('/^[a-f0-9]{64}$/D', $sourceVersion) !== 1)
				{
					return OpenAttempt::refused(OpenSignal::host(OpenReason::SourceChanged));
				}
				$url = $this->buildSignedEgressUrl($session->getExternalHash(), $session->getVersionId(),
					$session->isVersion() ? null : $sourceVersion);
				$body = SharedOpenRequest::restoreSourceAuthorization($snapshot, $url);
				if ($body === null)
				{
					return OpenAttempt::refused(OpenSignal::host(OpenReason::SourceChanged));
				}
			}
			else
			{
				$body = SharedOpenRequest::refreshSourceUrl($snapshot, $body['document'], time());
			}
			$docKey = HostDocumentKey::resolve($session);
			$client = $this->getProtocolClient();
			$fingerprint = $this->fingerprintOpen($client, $session, $docKey, $body);
			if ($fingerprint === null || $budget->remainingMs() <= 0)
			{
				return OpenAttempt::refused(OpenSignal::notSent());
			}
			$admitted = $this->beforeOpenDeadline($budget,
				static fn(): Result => $registry->admitOpenSend($token, $fingerprint));
			if (!$admitted->isSuccess())
			{
				$registryReason = $registry->getOpenRefusalDiagnostics($admitted)['registry_reason'] ?? null;
				if (in_array($registryReason, ['token_expired', 'attempt_stopped', 'outstanding_limit_reached'], true))
				{
					$original = $this->recoverOriginalDuringOpen($entry, $session, $client, $budget, $admitted);
					if ($original !== null)
					{
						return OpenAttempt::refused($original, $token);
					}
				}
				if (SessionRegistry::isReplaceableExpiredOpen($admitted))
				{
					return OpenAttempt::endedReservation($token, OpenSignal::host(OpenReason::UnclassifiedRefusal), sent: false);
				}
				return $this->refusedOpenAttempt($admitted, $token);
			}
			$right = $admitted->getData()['right'];
			$trusted = !$client instanceof ProtocolClient || $client->isTrustedTransport();
			if ($budget->remainingMs() <= 0)
			{
				$registry->settleOpenSend($right, true);
				return OpenAttempt::refused(OpenSignal::notSent());
			}
			if ($this->openObservationScope !== null)
			{
				$this->openObservationScope->documentSession = $session;
				$this->openObservationScope->attempts++;
				$this->openObservationScope->protocolContext->beginOpenAttempt();
			}
			$sentId = $token;
			$result = $client->open($docKey, $body, $budget->deadlineForOpen());
			if (!$result->isSuccess())
			{
				$settled = $this->settleFailedSend($registry, $docKey, $right, $result, $trusted);
				$error = $this->firstOpenError($result->getErrors());
				$data = $error?->getCustomData();
				if (($data['requestSent'] ?? null) === false)
				{
					return OpenAttempt::refused(OpenSignal::notSent());
				}
				if (!$trusted || ($data['responseVerified'] ?? null) !== true || !is_int($data['httpStatus'] ?? null)
					|| (in_array($data['httpStatus'], [502, 504], true) && ($data['platformCode'] ?? null) === null))
				{
					return OpenAttempt::refused(OpenSignal::transportUnknown(), $token);
				}
				$platformResponded = true;
				$signal = OpenSignal::platform($data['httpStatus'], $data['platformCode'] ?? null,
					true, $this->extractRetryAfter($error), $data['platformReason'] ?? null);
				if ([$signal->httpStatus, $signal->platformCode] === [502, 'pull_failed']
					&& $budget->remainingMs() > 0
					&& $this->sourceChangedDuringPull($session, $body['document']['source_version'] ?? null))
				{
					$refused = $this->beforeOpenDeadline($budget, static fn(): Result => $registry->refuseOpen($token));
					if ($refused->isSuccess() && ($refused->getData()['marked'] ?? false) === true)
					{
						return OpenAttempt::endedReservation($token, OpenSignal::host(OpenReason::SourceChanged), sent: true);
					}
				}
				$terminal = match ([$signal->httpStatus, $signal->platformCode])
				{
					[409, 'open_session_closed'] => OpenAttemptState::CANDIDATE_CLOSED,
					[410, 'open_session_expired'] => OpenAttemptState::CANDIDATE_EXPIRED,
					default => null,
				};
				if ($terminal !== null)
				{
					if (($settled['finalized'] ?? false) && $settled['candidate'] === $terminal
						&& ($terminal !== OpenAttemptState::CANDIDATE_CLOSED || is_string($settled['owner'])))
					{
						return OpenAttempt::endedReservation($token, $signal, sent: true);
					}
					return OpenAttempt::refused(OpenSignal::host(OpenReason::OpenInProgress), $token, platformResponded: true);
				}
				if ([$signal->httpStatus, $signal->platformCode] === [410, 'document_key_retired'])
				{
					$original = $this->recoverOriginalDuringOpen($entry, $session, $client, $budget, $result);
					if ($original !== null)
					{
						return OpenAttempt::refused($original, $token, platformResponded: true);
					}
				}
				return OpenAttempt::refused($signal, $token);
			}
			if (!is_array($result->getData()['config'] ?? null))
			{
				$registry->settleOpenSend($right, false);
				return OpenAttempt::refused(OpenSignal::transportUnknown(), $token);
			}
			$platformResponded = true;
			$completed = $this->completeOpenedSession($session, $registry, $token, $result,
				sendRight: $right, trustedTransport: $trusted);
			$config = $completed->getData()['editorConfig'] ?? null;
			if (!$completed->isSuccess() || !$config instanceof EditorConfigResponse)
			{
				return OpenAttempt::refused($this->operationRegistrySignal($completed), $token, platformResponded: true);
			}
			ServiceLocator::getInstance()->get(DownloadAccess::class)->invalidateObjectOption((int)$session->getObjectId());
			$after = $entry->refresh();
			if (!$after || ($session->isView() ? !$registry->allowsViewConfig($session, $token, $after) : !$after->matches($session))
				|| ($canDownload && !$this->canDownloadOperationSource($after, $session)))
			{
				return OpenAttempt::refused(OpenSignal::host(OpenReason::AccessDenied), $token);
			}
			return OpenAttempt::opened(
				$config->getOpenConfig(), $token,
				EditorPresentation::forAcceptedSession($after, $session, $canDownload, $pageDownloadProof),
			);
		}
		catch (\Throwable)
		{
			return OpenAttempt::refused($sentId === null ? OpenSignal::host(OpenReason::StateFailed)
				: OpenSignal::transportUnknown(), $sentId, platformResponded: $platformResponded);
		}
	}

	private function beforeOpenDeadline(Document\Vibeoffice\OpeningBudget $budget, \Closure $work): Result
	{
		return Document\Vibeoffice\SqlDeadlineScope::run($budget->deadlineForOpen(),
			static fn(): Result => Document\Vibeoffice\DocumentStateRepository::withoutLockWait($work));
	}

	private function recoverOriginalDuringOpen(
		EntryAdmission $entry,
		DocumentSession $session,
		ProtocolClientInterface $client,
		Document\Vibeoffice\OpeningBudget $budget,
		Result $refusal,
	): ?OpenSignal
	{
		if (!$session->isEdit() || !$client instanceof Document\Vibeoffice\Clients\RetainedRetirementClientInterface)
		{
			return null;
		}
		try
		{
			$original = (new Document\Vibeoffice\StuckOriginalRecovery())->tryRecover(
				$session, $client, $budget->deadlineForOpen(), fn() => $this->validateOperationAccess($entry, $session), $refusal,
			);
		}
		catch (\Throwable)
		{
			return null;
		}
		if ($original === null || $original === $refusal)
		{
			return null;
		}

		$signal = match ($original->getError()?->getCustomData()['hostCode'] ?? null)
		{
			Document\Vibeoffice\StuckOriginalRecovery::REOPEN_HOST_CODE => OpenSignal::host(OpenReason::OriginalGenerationRetired),
			Document\Vibeoffice\StuckOriginalRecovery::PENDING_HOST_CODE => OpenSignal::host(OpenReason::OriginalRetirementPending),
			default => $this->operationRegistrySignal($original),
		};
		if (in_array($signal->hostReason, [OpenReason::AccessDenied, OpenReason::SourceChanged], true))
		{
			if (!$entry->refresh()?->verifyEditAccess()->isSuccess())
			{
				return OpenSignal::host(OpenReason::AccessDenied);
			}
			if ($signal->hostReason === OpenReason::AccessDenied)
			{
				return OpenSignal::host(OpenReason::StateFailed);
			}
		}

		return $signal;
	}

	private function sourceChangedDuringPull(DocumentSession $session, ?string $sentSourceVersion): bool
	{
		if (!$session->isEdit() || $session->isVersion() || $sentSourceVersion === null)
		{
			return false;
		}

		$current = $this->fetchMasterSource((int)$session->getObjectId());

		return $current !== null && (int)$current['DELETED_TYPE'] === Disk\Internals\ObjectTable::DELETED_TYPE_NONE
			&& $current['GLOBAL_CONTENT_VERSION'] !== null && (int)$current['FILE_ID'] > 0
			&& !hash_equals(EgressUrlSignatureCheck::sourceVersion(
				(int)$current['FILE_ID'], (int)$current['GLOBAL_CONTENT_VERSION'],
			), $sentSourceVersion);
	}

	private function canDownloadOperationSource(EntryAdmission $fresh, DocumentSession $session): bool
	{
		$this->shortLinkOpening = $fresh->shortLink;
		$this->classicLinkSource = $fresh->shortLink === null ? $fresh->link : null;
		if ($fresh->unifiedObjectLevel !== null)
		{
			$this->unifiedLinkAccessLevel = $fresh->unifiedObjectLevel;
			if ($fresh->unifiedObjectLevel->canEdit())
			{
				return true;
			}
			// Use the selected source's storage and a new rights context after the network boundary.
			$realId = (int)$fresh->file->getRealObjectId();
			ServiceLocator::getInstance()->get(Disk\Public\Provider\ExternalLinkProvider::class)->forgetUnifiedLinkAccessCheck($realId);
			Disk\Internal\Repository\UnifiedLinkAccessRepository::forgetCachedLevel($realId);
			$userId = $this->getCurrentUser()?->getId();
			if ($fresh->attachment?->canDownload($userId))
			{
				return true;
			}
			$security = $fresh->file->getStorage()?->getProxyType()->getSecurityContextByUser($userId);
			if ($security instanceof Disk\Security\DiskSecurityContext)
			{
				$security->checkUnifiedLink(true);
			}
			return $security !== null && $fresh->file->canDownload($security);
		}
		$this->unifiedLinkAccessLevel = $fresh->channel === 'unified' ? $this->resolveConfigAccessLevel($session) : null;
		return match ($fresh->channel)
		{
			'external' => $this->canDownloadByExternalLink($session, $fresh->link),
			'unified' => $this->canDownloadByUnifiedLink($session, $this->unifiedLinkAccessLevel),
			default => $this->canDownloadByCurrentUser($session),
		};
	}

	private function refusedOpenAttempt(Result $result, ?string $expectedId): OpenAttempt
	{
		$signal = $this->operationRegistrySignal($result);
		$id = $signal->hostReason === OpenReason::RegistryBusy
			? ($result->getError()?->getCustomData()['readmitOpenId'] ?? null) : null;
		if ($id !== null && $expectedId !== null && $id !== $expectedId)
		{
			return OpenAttempt::refused(OpenSignal::host(OpenReason::AccessDenied));
		}

		return OpenAttempt::refused($signal, $id);
	}

	private function operationRegistrySignal(Result $result): OpenSignal
	{
		$code = $this->firstOpenError($result->getErrors())?->getCode();
		return OpenSignal::host(match ($code)
		{
			'open_identity_mismatch', 'vibeoffice_access_denied', 'open_access_revoked' => OpenReason::AccessDenied,
			'vibeoffice_lock_timeout' => OpenReason::LockTimeout,
			OpenFailureCode::SOURCE_CHANGED => OpenReason::SourceChanged,
			SessionRegistry::ERROR_CODE_BUSY => OpenReason::RegistryBusy,
			'vibeoffice_transition_busy' => OpenReason::TransitionBusy,
			default => is_string($code) ? (OpenReason::tryFrom($code) ?? OpenReason::StateFailed) : OpenReason::StateFailed,
		});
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
	 * capabilities. Null when the body cannot be bound unambiguously. With $legacyCapabilities it is the
	 * fingerprint a build before main-state-open-v1 gave the request; a client that binds no capabilities
	 * has none.
	 */
	private function fingerprintOpen(
		ProtocolClientInterface $client,
		DocumentSession $documentSession,
		string $hostDocKey,
		array $body,
		bool $legacyCapabilities = false,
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
			return $client->fingerprintOpen($hostDocKey, $body, $sourceBinding, $legacyCapabilities);
		}
		if ($legacyCapabilities)
		{
			return null;
		}

		$rawBody = OpenFingerprint::encodeBody($body);
		$maskedBody = $rawBody === null ? null : OpenFingerprint::maskRawBody($rawBody, $body);

		return $maskedBody === null
			? null
			: OpenFingerprint::digest(['client', $hostDocKey, $sourceBinding, $maskedBody])
		;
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
		$operationView = isset(Document\Vibeoffice\DocumentSessionManager::extractVoMetadata($documentSession)['viewKey']);
		$denied = $operationView
			? !$state || !SessionRegistry::allowsViewSource($documentSession, $state, $versionId, $sourceVersion)
			: $state && Document\Vibeoffice\SharedSessionScope::version($state) !== 0
				&& Document\Vibeoffice\SharedSessionScope::filter([$documentSession], $state) === [];
		if ($denied)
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
		// is the external OPEN action, which validates the selected link and current access.
		// canAccessSession→canEdit()→ExternalLink::allowEdit() would otherwise sign the full version
		// history for any authenticated user holding the session hash, regardless of file rights and
		// wider than the external link itself grants (the history is intentionally not exposed by link).
		if ($documentSession->getContext()?->getExternalLink() instanceof ExternalLink)
		{
			return $this->showNotFoundConfig();
		}

		// Re-check rights on the resolved session, do not trust the hash alone (same rule as
		// openDocument): the signed egress URLs are pulled later WITHOUT authentication,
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

	protected function getProtocolClient(): ProtocolClientInterface
	{
		return ProtocolClientFactory::create($this->openObservationScope?->protocolContext);
	}

	protected function getConfiguration(): Document\Vibeoffice\Configuration
	{
		return ServiceLocator::getInstance()->get('disk.vibeofficeConfiguration');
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
