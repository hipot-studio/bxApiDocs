<?php

use Bitrix\Disk;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Component\DocumentHeaderPage;
use Bitrix\Disk\Internal\Service\UnifiedLink\FileHandler\OpeningNoticeCodeAware;
use Bitrix\Disk\Internal\Service\UnifiedLink\ShortLinkOpening;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkUrl;
use Bitrix\Disk\Internals\BaseComponent;
use Bitrix\Disk\User;
use Bitrix\Disk\Document\OnlyOffice;
use Bitrix\Disk\Document\Vibeoffice;
use Bitrix\Disk\Internal\Access\DownloadAccess;
use Bitrix\Disk\Internal\Service\ExternalLink\ExternalLinkOpenPolicy;
use Bitrix\Disk\Internal\Service\ExternalLink\ExternalLinkPasswordService;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\Web\Json;
use Bitrix\Main\Web\Uri;

if(!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED!==true)die();

Loader::requireModule('disk');

/**
 * Server-rendered shell for the Vibeoffice document editor.
 *
 * The platform-signed open config is passed to the browser without modification.
 */
class CDiskFileEditorVibeofficeComponent extends BaseComponent implements Controllerable
{
	use DocumentHeaderPage;

	private const TERMINAL_HOST_OPEN_FAILURE_CODES = [
		'open_authority_mismatch',
		'open_access_revoked',
		'open_identity_mismatch',
		'open_operation_expired',
		'open_recovery_budget_exhausted',
		'vibeoffice_session_closed',
		'open_operation_unresolved',
		'connection_binding_pending',
		'saved_state_unknown',
		Vibeoffice\OpenFailureCode::OpenFailed->value,
	];

	private const OPENING_NOTICE_CODES = [
		OpeningNoticeCodeAware::OBJECT_LOCK_EDIT_VIEW,
	];
	// A single leading slash, then no scheme, no second slash, no backslash and no control character:
	// what is left addresses this portal alone.
	private const SAME_PORTAL_PATH_PATTERN = '#^/(?!/)[^\\\\\x00-\x1F\x7F]*$#D';

	protected User $currentUser;
	protected UnifiedLinkAccessService $unifiedLinkAccessService;
	protected UnifiedLinkUrl $unifiedLinkUrl;
	private bool $unifiedLinkMode = false;
	/** The short opening the editor is shown for, resolved again right before the config is built. */
	private ?ShortLinkOpening $shortLinkOpening = null;
	private ?\stdClass $openObservationScope = null;

	public function executeComponent()
	{
		$injectedScope = $this->arParams['OPEN_OBSERVATION_SCOPE'] ?? null;
		$displayOnly = in_array(
			$this->arParams['TEMPLATE'] ?? null,
			['not-found', 'cloud-error', 'limit-exceeded', 'connecting', 'historical-confirmation-unavailable', 'saving'],
			true,
		);
		$ownsScope = !($injectedScope instanceof \stdClass) && !$displayOnly;
		$this->openObservationScope = $injectedScope instanceof \stdClass
			? $injectedScope
			: ($ownsScope ? Disk\Controller\Vibeoffice::createOpenObservationScope('component') : null)
		;
		try
		{
			$userId = (int)(CurrentUser::get()->getId() ?? 0);
			if ($this->openObservationScope !== null)
			{
				$this->openObservationScope->userId ??= $userId > 0 ? $userId : null;
			}
			return parent::executeComponent();
		}
		catch (\Throwable $e)
		{
			Disk\Controller\Vibeoffice::markOpenObservationFailure(
				$this->openObservationScope,
				'open_exception',
				true,
			);
			throw $e;
		}
		finally
		{
			if ($ownsScope)
			{
				Disk\Controller\Vibeoffice::finishOpenObservationScope($this->openObservationScope);
			}
			$this->openObservationScope = null;
		}
	}

	protected function runProcessingExceptionComponent(Exception $e)
	{
		if ($this->openObservationScope !== null)
		{
			Disk\Controller\Vibeoffice::markOpenObservationFailure(
				$this->openObservationScope,
				'open_exception',
				true,
			);
		}
		return parent::runProcessingExceptionComponent($e);
	}

	protected function processBeforeAction($actionName)
	{
		$this->initializeRecoveryNotice();
		if (!Vibeoffice\VibeofficeHandler::isEnabled())
		{
			// vibeoffice is switched off on the portal: render the "editor unavailable" surface
			// instead of returning a silent false (which left the user with a blank panel).
			// Reuse the existing cloud-error template — the generic "could not open the editor"
			// page shared with the platform-open-failure path.
			$this->renderOpenFailureScreen(null, 'cloud-error');
			Disk\Controller\Vibeoffice::markOpenObservationFailure($this->openObservationScope, 'feature_disabled');

			return false;
		}

		$serviceLocator = ServiceLocator::getInstance();
		$this->unifiedLinkAccessService = $serviceLocator->get(UnifiedLinkAccessService::class);
		$this->unifiedLinkUrl = $serviceLocator->get(UnifiedLinkUrl::class);

		return parent::processBeforeAction($actionName);
	}

	public function prepareParams()
	{
		parent::prepareParams();

		if (!isset($this->arParams['EDITOR_MODE']))
		{
			$this->arParams['EDITOR_MODE'] = OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL;
		}

		if (CurrentUser::get()->getId())
		{
			$this->currentUser = User::getById(CurrentUser::get()->getId());
		}
		else
		{
			$this->currentUser = Disk\Document\Models\GuestUser::create();
		}

		$this->unifiedLinkMode = (bool)($this->arParams['UNIFIED_LINK_MODE'] ?? false);
	}

	public function configureActions()
	{
		return [];
	}

	protected function processActionDefault()
	{
		$this->initializeRecoveryNotice();
		$this->arResult['UNIFIED_LINK_MODE'] = $this->unifiedLinkMode;
		$this->arResult['FILE_UNIQUE_CODE'] = $this->arParams['FILE_UNIQUE_CODE'] ?? '';
		$this->arResult['INITIAL_NOTICE'] = $this->getOpeningNoticeCode() !== null;
		$this->arResult['SIGN_PLACEHOLDERS_ENABLED'] = $this->isSignPlaceholdersEnabled();

		$this->arResult['OPEN_ADMISSION_FAILURE'] = $this->arParams['OPEN_ADMISSION_FAILURE'] ?? null;
		$this->arResult['OPEN_RETRY_URL'] = $this->arParams['OPEN_RETRY_URL'] ?? null;
		if (($this->arParams['TEMPLATE'] ?? null) === 'saving' && $this->arResult['OPEN_ADMISSION_FAILURE'] !== null)
		{
			$this->arResult['OPEN_AUTOMATIC_RETRY_URL'] = $this->arParams['OPEN_AUTOMATIC_RETRY_URL']
				?? $this->arResult['OPEN_RETRY_URL'];
			$this->arResult['OPEN_OPERATION_REMAINING_MS'] = $this->arParams['OPEN_OPERATION_REMAINING_MS'] ?? null;
			$this->arResult['OPEN_ADMISSION_RETRY_POST'] = $this->arParams['OPEN_ADMISSION_RETRY_POST'] ?? null;
			$this->includeComponentTemplate('saving');

			return;
		}

		if (in_array($this->arParams['TEMPLATE'] ?? null, [
			'not-found', 'cloud-error', 'limit-exceeded', 'connecting',
			'historical-confirmation-unavailable',
		], true))
		{
			$this->renderOpenFailureScreen(null, $this->arParams['TEMPLATE']);

			return;
		}

		/** @var Disk\Document\Models\DocumentSession $documentSession */
		$documentSession = $this->arParams['DOCUMENT_SESSION'];
		if ($this->openObservationScope !== null)
		{
			$this->openObservationScope->documentSession = $documentSession;
			if ($documentSession instanceof Disk\Document\Models\DocumentSession)
			{
				$requestedMode = $this->getOpeningNoticeCode() === OpeningNoticeCodeAware::OBJECT_LOCK_EDIT_VIEW
					? 'edit' : ($this->arParams['TRUSTED_OPENING']['requestedMode'] ?? null);
				$this->openObservationScope->requestedMode ??= in_array($requestedMode, ['view', 'edit'], true)
					? $requestedMode : Vibeoffice\Logging\DiagnosticContext::sessionMode($documentSession);
			}
		}

		$this->arResult['EXTERNAL_LINK_MODE'] = (bool)($this->arParams['EXTERNAL_LINK_MODE'] ?? false);

		if (!$this->guardShortLinkOpening($documentSession))
		{
			$this->renderOpenFailureScreen(null, 'not-found');

			return;
		}

		$recoveryOpening = $this->arParams['TRUSTED_OPENING'] ?? [];
		$recoveryOpening['externalLinkMode'] = $this->arResult['EXTERNAL_LINK_MODE'];
		$recoveryDestination = $this->shortLinkOpening?->getCanonicalUrl()
			?? Vibeoffice\RestartTarget::build($documentSession, $recoveryOpening)
		;
		$this->arResult['RECOVERY_NOTICE_CONTEXT'] = Vibeoffice\RecoveryNoticeContext::build(
			$documentSession, $recoveryOpening, (int)(CurrentUser::get()->getId() ?? 0), $recoveryDestination,
		);
		$saveRecoveryExhausted = ($this->arParams['OPEN_SAVE_RECOVERY_RETRY_EXHAUSTED'] ?? false) === true;
		if ($saveRecoveryExhausted || ($this->arParams['OPEN_SAVE_RECOVERY_ADMISSION_PENDING'] ?? false) === true)
		{
			$this->arResult['OPEN_RETRY_URL'] = $recoveryDestination;
			$this->arResult['OPEN_AUTOMATIC_RETRY_URL'] = $this->arParams['OPEN_SAVE_RECOVERY_RETRY_URL'] ?? null;
			$this->arResult['OPEN_AUTOMATIC_RETRY_DISABLED'] = $saveRecoveryExhausted;
			$this->arResult['SAVE_RECOVERY_PENDING'] = !$saveRecoveryExhausted;
			$operation = $this->arParams['OPENING_OPERATION'] ?? null;
			if ($operation instanceof Vibeoffice\OpeningOperation)
			{
				$this->arResult['OPEN_OPERATION_REMAINING_MS'] = $operation->remainingMs();
			}
			$this->includeComponentTemplate('saving');

			return;
		}

		if ($documentSession->isNonActive())
		{
			if ($documentSession->isEdit())
			{
				Disk\Controller\Vibeoffice::markOpenObservationFailure(
					$this->openObservationScope,
					'session_nonactive',
				);
				Disk\Controller\Vibeoffice::observeOpenRefusal(
					$this->openObservationScope,
					Vibeoffice\Logging\OpenRefusalReason::SessionInactive,
				);
				$this->renderOpenFailureScreen($documentSession, 'cloud-error');

				return;
			}

			$documentSession->setAsActive();
		}

		// The platform builds & signs the config; the backend proxies the open-response
		// (DTO-EDITORCONFIG) verbatim. The component does NOT construct or sign it.
		//
		// The config channel is chosen by the access context of the visitor:
		//  - EXTERNAL_LINK_MODE: the visitor is anonymous (no portal session). Route to the
		//    external channel, which authorizes by the ExternalLink (validity/password/allowEdit)
		//    instead of a CurrentUser; otherwise the internal channel would return null for a
		//    guest (canAccessSession dereferences getCurrentUser()) and the editor would show a
		//    cloud-error.
		//  - unifiedLinkMode: the visitor is a logged-in portal user whose access to the file may
		//    come ONLY through the unified link (no direct canUserRead/canUserEdit). The internal
		//    channel (canAccessSession) would refuse them with a cloud-error, breaking parity with
		//    OnlyOffice; route to the unified-link channel, which authorizes (fail-closed) by the
		//    same UnifiedLinkAccessService the OnlyOffice shell and the upstream renderer use.
		//  - otherwise: the ordinary in-portal path with direct rights uses the internal channel
		//    as-is.
		/**
		 * @see \Bitrix\Disk\Controller\Vibeoffice::getEditorConfigAction
		 * @see \Bitrix\Disk\Controller\Vibeoffice::getEditorConfigForExternalLinkAction
		 * @see \Bitrix\Disk\Controller\Vibeoffice::getEditorConfigForUnifiedLinkAction
		 */
		$restoredCapacityView = (bool)($this->arParams['CAPACITY_FALLBACK'] ?? false);
		// Capture the original EDIT route before config generation can release its session.
		$capacityRetryTarget = ($documentSession->isEdit() || $restoredCapacityView)
			&& ($this->arParams['TRUSTED_OPENING']['type'] ?? null) === DocumentSession::TYPE_EDIT
			? $this->buildCapacityRetryUrl($documentSession)
			: null;
		$controller = new Disk\Controller\Vibeoffice();
		$controller->setCurrentUser(CurrentUser::get());
		$controller->setOriginalRecoveryNavigation(
			isset($this->arParams['OPEN_RETIRED_ORIGINAL_RETRY_URL']),
			($this->arParams['ORIGINAL_RECOVERY_RETRY'] ?? false) === true,
		);
		if ($this->openObservationScope !== null)
		{
			$controller->setOpenObservationScope($this->openObservationScope);
		}
		$pullRetryMarked = $this->hasValidPullRetryMark($documentSession);
		if ($pullRetryMarked)
		{
			$controller->markPullRetryAttempt();
		}
		// The ROL-102 owner approved the opening deadline in #262137.
		$openingBudget = $this->arParams['OPENING_BUDGET'] ?? null;
		if ($openingBudget instanceof Vibeoffice\OpeningBudget)
		{
			$controller->setOpeningBudget($openingBudget);
		}
		else
		{
			$openingBudget = null;
		}
		$openingOperation = $this->arParams['OPENING_OPERATION'] ?? null;
		if (!$openingOperation instanceof Vibeoffice\OpeningOperation)
		{
			$openingOperation = null;
		}
		if ($this->arResult['EXTERNAL_LINK_MODE'])
		{
			$openConfig = $controller->getEditorConfigForExternalLinkAction($documentSession);
		}
		elseif ($this->unifiedLinkMode)
		{
			// The source of a short opening goes to the config by the setter of this render, checked just above.
			$controller->setShortLinkOpening($this->shortLinkOpening);
			$classicLink = $this->arParams['CLASSIC_EXTERNAL_LINK'] ?? null;
			$controller->setClassicLinkSource($classicLink instanceof Disk\ExternalLink ? $classicLink : null);
			$openConfig = $controller->getEditorConfigForUnifiedLinkAction($documentSession);
		}
		else
		{
			$openConfig = $controller->getEditorConfigAction($documentSession);
		}
		$openingBudget ??= $controller->getOpeningBudget();
		$capacityOutcome = $controller->getCapacityFallbackOutcome();
		$capacityData = $capacityOutcome?->getData();
		$viewFallbackReason = $controller->getViewFallbackReason();
		$isCapacityFallback = $capacityOutcome !== null || $restoredCapacityView || $viewFallbackReason !== null;
		if ($isCapacityFallback)
		{
			$this->arResult['VO_OPEN_REFUSAL']['CAPACITY_FALLBACK'] = true;
			$this->arResult['CAPACITY_RETRY_URL'] = $capacityRetryTarget;
			if ($capacityRetryTarget !== null)
			{
				$this->arResult['CAPACITY_RETRY_POST'] = $this->getShortLinkEditRetryPost();
			}
			$this->arResult['OPEN_RETRY_URL'] = $capacityRetryTarget;
		}
		$openedDocumentSession = $controller->getOpenedDocumentSession();
		if (!is_array($openConfig) || $openedDocumentSession === null)
		{
			// Server-side open failure: invalid/unsigned config or platform refusal. The user
			// sees a server-rendered screen instead of a silent refusal; the controller errors are
			// collapsed for the user but logged here so the diagnostics are not lost.
			$errors = $controller->getErrors();
			$this->arResult['OPEN_ADMISSION_FAILURE'] = Vibeoffice\OpenFailureScreen::diagnostic(
				$errors[0] ?? null, ($this->openObservationScope->protocolContext ?? null)?->getTraceId(),
			);
			foreach ($errors as $error)
			{
				if (in_array($error->getCode(), [Vibeoffice\OpenFailureCode::NoGrant->value,
					Vibeoffice\OpenFailureCode::Auth->value, 'not_found', 'open_access_revoked',
					'open_identity_mismatch', 'open_authority_mismatch'], true))
				{
					$this->arResult['RECOVERY_NOTICE_CONTEXT'] = null;
					break;
				}
			}
			$failedSession = $capacityOutcome !== null ? $capacityData['view'] : $documentSession;
			Vibeoffice\Logging\LoggerProvider::get('disk.vibeoffice.component')->warning(
				'vibeoffice component',
				[
					'operation' => 'component',
					'code' => 'component_failed',
					'document_session_id' => (int)$documentSession->getId(),
					'exception_class' => null,
				],
			);
			$this->arResult['OPEN_RETRY_DELAY'] = $this->resolveOpenRetryDelay($errors);
			$template = $this->chooseOpenFailureTemplate($errors);
			$pullRetryUrl = $template === 'saving' ? null : $this->buildPullRetryUrl($documentSession);
			$pullDiagnostic = $template === 'saving'
				? null
				: Vibeoffice\PullTimeoutOutcome::diagnostic($errors, $pullRetryMarked, $pullRetryUrl)
			;
			$pullOutcome = $pullDiagnostic['screen_kind'] ?? null;
			if ($pullOutcome !== null)
			{
				$template = $pullOutcome;
				$this->arResult['PULL_RETRY_POST'] = $pullRetryUrl === null
					? null
					: $this->getPullRetryPost($documentSession, $pullRetryUrl)
				;
			}
			if ($pullOutcome === Vibeoffice\PullTimeoutOutcome::LOADING)
			{
				$this->arResult['PULL_RETRY_URL'] = Vibeoffice\PullRetryMark::withMark(
					$pullRetryUrl,
					$this->issuePullRetryMark($failedSession ?? $documentSession),
				);
				$this->arResult['PULL_RETRY_DELAY'] = Vibeoffice\PullTimeoutOutcome::retryDelay($errors);
			}
			elseif ($pullOutcome === Vibeoffice\PullTimeoutOutcome::FAILED)
			{
				$this->arResult['OPEN_RETRY_URL'] = $pullRetryUrl;
			}
			if ($pullDiagnostic !== null)
			{
				$observedSession = $this->openObservationScope->documentSession ?? $documentSession;
				Vibeoffice\Logging\LoggerProvider::get('disk.vibeoffice.open')->warning(
					'vibeoffice pull retry decision',
					[
						'trace_id' => ($this->openObservationScope->protocolContext ?? null)?->getTraceId(),
						'document_session_id' => (int)$observedSession->getId(),
					] + $pullDiagnostic,
				);
			}
			if (
				$template === 'saving'
				&& ($openingBudget !== null || $openingOperation !== null)
				&& !$isCapacityFallback
			)
			{
				$this->prepareSavingRetry($recoveryDestination, $errors);
			}
			if ($template === 'saving' && !$isCapacityFallback && $openingOperation !== null)
			{
				$this->arResult['OPEN_RETRY_URL'] ??= $recoveryDestination;
				$this->arResult['OPEN_OPERATION_REMAINING_MS'] = $openingOperation->remainingMs();
				if ($openingOperation->isExhausted())
				{
					$this->arResult['OPEN_AUTOMATIC_RETRY_DISABLED'] = true;
				}
			}
			$unknownOutcome = false;
			foreach ($errors as $error)
			{
				if ($error->getCode() === Vibeoffice\SessionRegistry::ERROR_CODE_OPEN_UNRESOLVED)
				{
					$unknownOutcome = true;
				}
				$errorData = $error->getCustomData();
				if (in_array($error->getCode(), [
					'connection_binding_pending',
					Vibeoffice\SessionRegistry::ERROR_CODE_OPEN_SEALED,
					Vibeoffice\SessionRegistry::ERROR_CODE_OPEN_ATTEMPT_MISSING,
				], true))
				{
					$this->arResult['OPEN_FAILURE_KIND'] = $error->getCode();
					$this->arResult['OPEN_RETRY_URL'] = $this->resolveOpenFailureRetryUrl(
						$capacityRetryTarget, $isCapacityFallback,
					);

					break;
				}
				if (is_array($errorData) && ($errorData['hostCode'] ?? null) === 'open_recovery_pending')
				{
					$this->arResult['OPEN_RECOVERY'] = array_intersect_key($errorData,
						array_flip(['recoveryId', 'remainingMs', 'resolveCalls']));
				}
				if ($error->getCode() === Vibeoffice\OpenFailureCode::SaveRefused->value)
				{
					$this->arResult['OPEN_FAILURE_KIND'] = 'save_refused';
					$this->arResult['SAVE_REFUSAL_REASON'] = $failedSession ? $this->findSavedRefusalReason($failedSession) : null;

					break;
				}
				if ($capacityOutcome === null && $error->getCode() === Vibeoffice\OpenFailureCode::CapacityFull->value)
				{
					$this->arResult['OPEN_RETRY_URL'] = $this->buildCapacityRetryUrl($documentSession);

					break;
				}
				$customData = $error->getCustomData();
				if (
					$error->getCode() === Vibeoffice\SessionRegistry::ERROR_CODE_OPEN_EXPIRED
					&& is_array($customData)
					&& ($customData[Vibeoffice\SessionRegistry::ERROR_DATA_SESSION_REPLACEABLE] ?? null) === true
				)
				{
					$this->arResult['OPEN_FAILURE_KIND'] = 'open_operation_stuck';

					break;
				}
				if (in_array($error->getCode(), [
					'open_operation_expired',
					'open_recovery_budget_exhausted',
					'vibeoffice_open_deadline',
				], true))
				{
					$this->arResult['OPEN_FAILURE_KIND'] = 'open_operation_expired';
					$this->arResult['OPEN_RETRY_URL'] = $this->resolveOpenFailureRetryUrl(
						$capacityRetryTarget,
						$isCapacityFallback,
						$error->getCode() === 'open_recovery_budget_exhausted' && is_array($errorData)
							? ($errorData['retryNonce'] ?? null)
							: null,
					);

					break;
				}
			}

			if ($template === 'cloud-error' && $unknownOutcome && !isset($this->arResult['OPEN_FAILURE_KIND']))
			{
				$this->arResult['OPEN_FAILURE_KIND'] = Vibeoffice\SessionRegistry::ERROR_CODE_OPEN_UNRESOLVED;
				$this->arResult['OPEN_RETRY_URL'] = $this->resolveOpenFailureRetryUrl(
					$capacityRetryTarget, $isCapacityFallback,
				);
			}

			if ($capacityOutcome === null && $this->shouldReleaseAfterOpenFailure($template, $errors))
			{
				if ($documentSession->isView() && $this->hasTerminalHostOpenFailure($errors))
				{
					$this->deactivateFailedViewSession($documentSession);
				}
				else
				{
					$this->releaseFailedEditSession($documentSession, $template === 'no-capacity');
				}
			}
			if ($template === Vibeoffice\PullTimeoutOutcome::LOADING)
			{
				$this->includeComponentTemplate($template);

				return;
			}
			if ($template === 'saving')
			{
				$this->includeComponentTemplate('saving');
				return;
			}
			$this->renderOpenFailureScreen(
				$failedSession, $template, $capacityOutcome !== null ? DocumentSession::TYPE_VIEW : null,
			);

			return;
		}

		if ($isCapacityFallback && !$this->arResult['EXTERNAL_LINK_MODE'] && !$this->unifiedLinkMode)
		{
			Vibeoffice\RestartTarget::rememberCapacityView(
				$this->arParams['CAPACITY_SOURCE']
					?? Vibeoffice\DocumentSessionManager::snapshotSession($this->arParams['DOCUMENT_SESSION']),
				$openedDocumentSession,
				$this->arParams['TRUSTED_OPENING'] ?? [], $this->arParams['OPENING_CONTEXT'] ?? '',
				(int)CurrentUser::get()->getId(),
			);
		}
		$this->arResult['RECOVERY_NOTICE_CONTEXT'] = Vibeoffice\RecoveryNoticeContext::build(
			$openedDocumentSession, $recoveryOpening, (int)(CurrentUser::get()->getId() ?? 0), $recoveryDestination,
		);
		$documentSession = $openedDocumentSession;
		if ($capacityOutcome === null && $documentSession->isView())
		{
			$this->releaseFailedEditSession($this->arParams['DOCUMENT_SESSION']);
		}
		$this->arParams['DOCUMENT_SESSION'] = $documentSession;
		$this->arResult['VO_OPEN_REFUSAL'] = [
			'VIEW_ONLY_BY_FORMAT' => $this->isViewOnlyByFormat($documentSession),
			'CAPACITY_FALLBACK' => $isCapacityFallback,
			'REASON' => $viewFallbackReason,
			'NOTICE_MESSAGE' => $viewFallbackReason === 'doc_full'
				? 'DISK_FILE_EDITOR_VIBEOFFICE_DOC_FULL_NOTICE'
				: 'DISK_FILE_EDITOR_VIBEOFFICE_NO_CAPACITY_EDIT_TITLE'
			,
		];
		$this->arResult['DOCUMENT_SESSION'] = [
			'ID' => $documentSession->getId(),
			'HASH' => $documentSession->getExternalHash(),
			'IS_STABLE_VIEW' => $documentSession->isView()
				&& Vibeoffice\HostDocumentKey::isStable(Vibeoffice\HostDocumentKey::resolve($documentSession)),
			'CONTENT_VERSION_SNAPSHOT' => $documentSession->getContentVersionSnapshot(),
			'IS_HISTORICAL_VERSION' => $documentSession->isVersion(),
		];
		$this->arResult['OBJECT'] = [
			'ID' => $documentSession->getObjectId(),
			'NAME' => $documentSession->getObject()->getName(),
			'SIZE' => $documentSession->getObject()->getSize(),
			'SIZE_READABLE' => CFile::FormatSize($documentSession->getObject()->getSize()),
			'DOC_TYPE' => Disk\Analytics\Enum\DocumentTypeEnum::getByExtension($documentSession->getObject()->getExtension())?->value,
		];
		$this->arResult['ATTACHED_OBJECT'] = [
			'ID' => $documentSession->getContext()->getAttachedObjectId(),
		];
		// The address a closed editor returns to names viewing itself, so the server leaves it as asked
		// instead of choosing the mode for it and sending the reader straight back into editing.
		$this->arResult['LINK_OPEN_NEW_WINDOW'] = $this->shortLinkOpening?->getCanonicalUrl()
			?? $this->getLinkToView($documentSession, exactlyView: true)
		;
		$this->arResult['LINK_TO_DOWNLOAD'] = $this->getLinkToDownload($documentSession);
		$this->arResult['CAN_DOWNLOAD'] = $this->arResult['LINK_TO_DOWNLOAD'] !== '';
		// The engine draws the button of editing by the sole fact an address is there, so a document
		// the portal leaves to viewing - a restricted format, an exhausted personal quota - is given
		// none: the shared header names the reason instead (@see HeaderCompositionService).
		$this->arResult['LINK_TO_EDIT'] = !$isCapacityFallback && $documentSession->findEditingRefusal() === null
			? $this->getLinkToEdit()
			: '';

		$infoToken = Disk\Document\Online\UserInfoToken::generateTimeLimitedToken(
			$this->getUserIdForOnline(),
			$documentSession->getObject()->getRealObjectId(),
		);

		$this->arResult['CURRENT_USER_AS_GUEST'] = $this->currentUser instanceof Disk\Document\Models\GuestUser;
		$this->arResult['CURRENT_USER'] = Json::encode([
			'id' => $this->getUserIdForOnline(),
			'name' => $this->currentUser->getFormattedName(),
			'avatar' => $this->currentUser->getAvatarSrc(),
			'infoToken' => $infoToken,
		]);

		if (!$this->arResult['EXTERNAL_LINK_MODE'])
		{
			// An in-portal visitor without a storage of their own has nothing to open the document
			// from, so the page answers with the "not found" surface instead of an empty editor.
			$proxyTypeUser = Driver::getInstance()->getStorageByUserId($this->currentUser->getId())?->getProxyType();
			if (!$proxyTypeUser)
			{
				Disk\Controller\Vibeoffice::markOpenObservationFailure(
					$this->openObservationScope,
					'component_error_template',
				);
				$this->renderOpenFailureScreen(null, 'not-found');

				return;
			}
		}

		// The flat OpenConfig (doc_id/host_doc_key/joined/editor_key/rev/session_id/
		// session_expires_at/vo_sess/urls{}/config) is proxied straight from the platform
		// and inlined for the helper; the host never rebuilds or re-signs it.
		$this->arResult['OPEN_CONFIG'] = Json::encode($openConfig['openConfig'] ?? []);
		$this->arResult['EDITOR_DIAGNOSTIC_CONTEXT'] = $openConfig['diagnosticContext'] ?? null;
		$this->arResult['RESTART_TARGET'] = $isCapacityFallback
			? $capacityRetryTarget
			: $this->shortLinkOpening?->getCanonicalUrl()
				?? Vibeoffice\RestartTarget::build($documentSession, $this->arParams['TRUSTED_OPENING'] ?? [])
		;
		$this->arResult['SHORT_LINK'] = $this->shortLinkOpening === null ? null : [
			'URL' => $this->shortLinkOpening->getCanonicalUrl(),
			'CODE' => $this->shortLinkOpening->getCode(),
		];
		$this->arResult['HEADER_COMPOSITION'] = $this->buildHeaderComposition(
			$this->buildOpeningContext(
				$documentSession,
				$this->arResult['CAN_DOWNLOAD'] ? $this->arResult['LINK_TO_DOWNLOAD'] : '',
			),
		);

		// Reuse the existing Disk object pull channel (object_{id}) so an already-open VIEW
		// gets the live "content updated" host notification, mirroring the OnlyOffice shell
		// (CDiskFileEditorOnlyOfficeComponent). The forced-reload realtime tag is NOT carried
		// over: vibeoffice has no booster servers. The backend already emits the
		// `contentUpdated` pull command from File::uploadVersion(); here we only subscribe.
		$this->arResult['PULL_CONFIG'] = null;
		$this->arResult['PUBLIC_CHANNEL'] = null;
		$publicPullConfigurator = new Disk\Document\Online\PublicPullConfigurator();
		if ($publicPullConfigurator->getErrors())
		{
			$this->errorCollection->add($publicPullConfigurator->getErrors());
		}
		else
		{
			$realObjectId = $documentSession->getObject()->getRealObjectId();
			$this->arResult['PULL_CONFIG'] = $publicPullConfigurator->getConfig($realObjectId);
			$this->arResult['PUBLIC_CHANNEL'] = $publicPullConfigurator->getChannel($realObjectId)->getSignedPublicId();
		}

		$this->arResult['OPENING_BUDGET'] = $openingBudget?->toArray();
		$this->arResult['OPENING_OPERATION'] = $openingOperation?->toArray();
		$this->includeComponentTemplate();
	}

	/**
	 * Generate link for view document.
	 *
	 * @param Disk\Document\Models\DocumentSession $documentSession
	 * @param bool $exactlyView open document exactly in view mode instead of any side effects (for e.g. redirect)
	 * @return Uri|string
	 */
	protected function getLinkToView(
		Disk\Document\Models\DocumentSession $documentSession,
		bool $exactlyView = false,
	): string|Uri
	{
		if ($this->unifiedLinkMode)
		{
			$unifiedLinkOptions = $this->arParams['TRUSTED_OPENING']['unifiedOptions'] ?? [];
			$attachedObjectId = (int)$documentSession->getContext()?->getAttachedObjectId();
			if ($attachedObjectId > 0)
			{
				$unifiedLinkOptions['attachedId'] = $attachedObjectId;
			}
			$versionId = (int)$documentSession->getVersionId();
			if ($versionId > 0)
			{
				$unifiedLinkOptions['versionId'] = $versionId;
			}

			if ($exactlyView)
			{
				$unifiedLinkOptions['noRedirect'] = true;
				$unifiedLinkOptions['exactMode'] = true;
			}

			return $this->getUrlManager()->getUnifiedLink($documentSession->getFile(), $unifiedLinkOptions);
		}

		// In EXTERNAL_LINK_MODE the visitor is anonymous (no portal session): the internal
		// viewDocument action below is gated by a portal login (prefilter strictRight +
		// getCurrentUser()), so an anonymous "downgrade/reload to view" navigation (JS sets
		// document.location = linkToView on session close) would land on the login/403 page
		// instead of the public document. Route to the public external-link page (authorized by
		// the ExternalLink hash, not by a CurrentUser) so the guest stays on the public surface.
		if ($this->arResult['EXTERNAL_LINK_MODE'] ?? false)
		{
			$externalLink = $documentSession->getContext()?->getExternalLink();
			if ($externalLink instanceof Disk\ExternalLink)
			{
				$params = [
					'hash' => $externalLink->getHash(),
					'action' => 'default',
				];
				if ($exactlyView)
				{
					$params[Disk\Public\Service\UnifiedLink\UrlGenerator::QUERY_PARAM_EXACT_MODE] = 'Y';
				}

				return $this->getUrlManager()->getUrlExternalLink($params);
			}
		}

		// An edit session must not be passed to DocumentService::viewDocumentAction():
		// its stale-session rotation clones the original TYPE, which can keep the request
		// in edit mode. Start a fresh VIEW session through Vibeoffice so the session manager
		// applies the current content-version snapshot.
		$viewParams = [
			'objectId' => $documentSession->getObjectId(),
		];

		$attachedObjectId = (int)$documentSession->getContext()?->getAttachedObjectId();
		if ($attachedObjectId > 0)
		{
			$viewParams['attachedObjectId'] = $attachedObjectId;
		}

		$versionId = (int)$documentSession->getVersionId();
		if ($versionId > 0)
		{
			$viewParams['versionId'] = $versionId;
		}

		return (new Disk\Controller\Vibeoffice())->getActionUri('loadDocumentViewer', $viewParams);
	}

	protected function getLinkToDownload(
		Disk\Document\Models\DocumentSession $documentSession,
		bool $withoutSession = false,
	): string
	{
		$selection = Vibeoffice\OpenRoutePolicy::selectSession($documentSession);
		if ($selection === null || !$this->hasDownloadRight($documentSession))
		{
			return '';
		}

		$file = $selection['file'];
		$version = $selection['version'];
		if ($this->arResult['EXTERNAL_LINK_MODE'] ?? false)
		{
			$url = $this->arParams['LINK_TO_DOWNLOAD'] ?? '';

			return is_string($url) && preg_match(self::SAME_PORTAL_PATH_PATTERN, $url) === 1 ? $url : '';
		}

		if ($withoutSession)
		{
			return Vibeoffice\ConnectingScreen::downloadUrl(
				$file, $version, $documentSession->getContext()?->getAttachedObject(),
				(int)$this->currentUser->getId(), $this->unifiedLinkMode,
			);
		}
		else
		{
			$downloadUrl = (new Disk\Controller\DocumentService())->getActionUri(
				actionName: 'downloadDocument',
				params: [
					'documentSessionId' => $documentSession->getId(),
					'documentSessionHash' => $documentSession->getExternalHash(),
				],
			);
		}

		if ($this->unifiedLinkMode)
		{
			return $this->unifiedLinkUrl->addUlsToUrl(
				url: $downloadUrl,
				uls: $version
					? $this->unifiedLinkAccessService->getUlsForVersion($file->getId(), $version->getId())
					: $this->unifiedLinkAccessService->getUlsForObjectId($file->getId()),
			);
		}

		return $downloadUrl;
	}

	protected function canDownloadDocument(Disk\Document\Models\DocumentSession $documentSession): bool
	{
		return !empty($this->arResult['LINK_TO_DOWNLOAD']) && $this->hasDownloadRight($documentSession);
	}

	protected function hasDownloadRight(DocumentSession $documentSession): bool
	{
		if ($this->arResult['EXTERNAL_LINK_MODE'] ?? false)
		{
			$file = $documentSession->getFile();
			$link = $this->getPublicLink($documentSession);
			if (!$file || !$link instanceof Disk\ExternalLink
				|| !$link->getObject()
				|| !$this->publicLinkMatchesSessionContent($documentSession, $link)
				|| $link->isExpired()
				|| !ServiceLocator::getInstance()->get(ExternalLinkOpenPolicy::class)->canOpenByPortalPolicy($link)
				|| ($link->hasPassword()
					&& !ServiceLocator::getInstance()->get(ExternalLinkPasswordService::class)->isConfirmed($link)))
			{
				return false;
			}

			return $link->allowEdit()
				|| ServiceLocator::getInstance()->get(DownloadAccess::class)->checkExternalLink($file, $link);
		}

		$file = $documentSession->getFile();

		$securityContext = $file
			?->getStorage()
			->getCurrentUserSecurityContext(
				$this->arResult['EXTERNAL_LINK_MODE']
					|| $this->unifiedLinkMode,
			)
		;

		return $securityContext instanceof Disk\Security\SecurityContext
			&& $documentSession->canDownload($securityContext);
	}

	protected function getPublicLink(DocumentSession $session): ?Disk\ExternalLink
	{
		return $session->getContext()?->getExternalLink();
	}

	private function publicLinkMatchesSessionContent(DocumentSession $session, Disk\ExternalLink $link): bool
	{
		$file = $session->getFile();
		if (!$file)
		{
			return false;
		}
		$fileId = (int)$file->getRealObjectId();
		$linkObjectId = (int)$link->getObjectId();
		if ($linkObjectId !== $fileId)
		{
			$linkObject = $link->getObject();
			if (!$linkObject instanceof Disk\Folder || !(bool)Disk\Internals\ObjectPathTable::query()
				->setSelect(['ID'])
				->where('OBJECT_ID', $fileId)
				->where('PARENT_ID', $linkObjectId)
				->setLimit(1)
				->fetch())
			{
				return false;
			}
		}

		$versionId = (int)$session->getVersionId();

		return $link->isSpecificVersion()
			? $versionId > 0 && (int)$link->getVersionId() === $versionId
			: $versionId === 0;
	}

	protected function getUserIdForOnline(): int
	{
		if ($this->currentUser instanceof Disk\Document\Models\GuestUser)
		{
			return $this->currentUser->getUniqueId();
		}

		return $this->currentUser->getId();
	}

	/**
	 * The platform is still busy with the document - closing, saving or failing over - and the
	 * controller has already spent its retry budget on it. Such a refusal passes, so the reader gets
	 * the screen of the branch of saving with a button of retry instead of the generic failure.
	 *
	 * @param \Bitrix\Main\Error[] $errors
	 */
	private function chooseOpenFailureTemplate(array $errors): string
	{
		foreach ($errors as $error)
		{
			if ($error->getCode() === Vibeoffice\OpenFailureCode::InProgress->value)
			{
				return 'saving';
			}
		}
		foreach ($errors as $error)
		{
			$template = Vibeoffice\OpenFailureCode::tryFrom((string)$error->getCode())?->template();
			if ($template !== null)
			{
				return $template;
			}
		}

		return 'cloud-error';
	}

	/**
	 * The retry of an editor out of capacity stays on the original opening route.
	 */
	private function buildCapacityRetryUrl(DocumentSession $documentSession): ?string
	{
		return $this->shortLinkOpening?->getCanonicalUrl()
			?? Disk\Document\Vibeoffice\RestartTarget::build(
				$documentSession,
				$this->arParams['TRUSTED_OPENING'] ?? [],
			)
		;
	}

	private function buildPullRetryUrl(DocumentSession $session): ?string
	{
		$url = ($this->arParams['TRUSTED_OPENING'] ?? []) !== [] ? $this->buildCapacityRetryUrl($session) : null;
		if ($url !== null || !$session->isView())
		{
			return $url;
		}

		$requestUri = $_SERVER['REQUEST_URI'] ?? null;

		return is_string($requestUri) && preg_match(self::SAME_PORTAL_PATH_PATTERN, $requestUri) === 1
			? Vibeoffice\PullRetryMark::stripOpeningParameters($requestUri)
			: null;
	}

	private function getPullRetryPost(DocumentSession $session, string $retryUrl): ?array
	{
		if ($retryUrl !== $this->shortLinkOpening?->getCanonicalUrl())
		{
			return null;
		}
		if ($session->isEdit())
		{
			return $this->getShortLinkEditRetryPost();
		}

		return $this->getShortLinkOpenRetryContinuation()['post']
			?? ($this->getShortLinkViewContinuation()['post'] ?? []) + ['immediate_load' => 'Y']
		;
	}

	private function hasValidPullRetryMark(DocumentSession $session): bool
	{
		return (new Vibeoffice\PullRetryMark())->isValid(
			Vibeoffice\PullRetryMark::fromRequest(Application::getInstance()->getContext()->getRequest()),
			(int)$session->getObjectId(),
			$session->getVersionId() ?: null,
			(int)(CurrentUser::get()->getId() ?? 0),
		);
	}

	private function issuePullRetryMark(DocumentSession $session): string
	{
		$binding = $session->isEdit() ? Vibeoffice\SessionRegistry::findMatchingBinding($session) : null;
		$admissionId = ($binding['STATUS'] ?? null) === Vibeoffice\Models\PlatformSessionTable::STATUS_PENDING
			? (int)$session->getId()
			: null
		;

		return (new Vibeoffice\PullRetryMark())->issue(
			(int)$session->getObjectId(),
			$session->getVersionId() ?: null,
			(int)(CurrentUser::get()->getId() ?? 0),
			$admissionId,
		);
	}

	/** @param Error[] $errors */
	private function prepareSavingRetry(?string $recoveryDestination, array $errors): void
	{
		$this->arResult['OPEN_RETRY_URL'] = $recoveryDestination;
		$this->arResult['OPEN_AUTOMATIC_RETRY_URL'] = $this->arParams['OPEN_AUTOMATIC_RETRY_URL'] ?? null;
		foreach ($errors as $error)
		{
			$data = $error->getCustomData();
			if ($error->getCode() === Vibeoffice\OpenFailureCode::InProgress->value
				&& ($data['hostCode'] ?? null) === Vibeoffice\StuckOriginalRecovery::PENDING_HOST_CODE)
			{
				$url = $this->arResult['OPEN_AUTOMATIC_RETRY_URL'];
				$session = $this->arParams['DOCUMENT_SESSION'];
				if ($url !== null && ($this->arParams['TRUSTED_OPENING']['channel'] ?? null) === 'unified')
				{
					$url = Vibeoffice\PullRetryMark::withMark($url, (new Vibeoffice\PullRetryMark())->issue(
						(int)$session->getObjectId(), null, (int)CurrentUser::get()->getId(), (int)$session->getId(),
						retiringOriginal: true,
					));
				}
				$this->arResult['OPEN_AUTOMATIC_RETRY_URL'] = $url;
				$this->arResult['OPEN_AUTOMATIC_RETRY_DISABLED'] = $url === null;
				$this->arResult['SAVE_RECOVERY_PENDING'] = $url !== null;
				break;
			}
			if ($error->getCode() === Vibeoffice\OpenFailureCode::InProgress->value
				&& ($data['hostCode'] ?? null) === Vibeoffice\StuckOriginalRecovery::REOPEN_HOST_CODE)
			{
				$url = $this->arParams['OPEN_RETIRED_ORIGINAL_RETRY_URL'] ?? null;
				$this->arResult['OPEN_AUTOMATIC_RETRY_URL'] = $url;
				$this->arResult['OPEN_AUTOMATIC_RETRY_DISABLED'] = $url === null;
				$this->arResult['SAVE_RECOVERY_PENDING'] = $url !== null;
				break;
			}
			if ($error->getCode() === Vibeoffice\OpenFailureCode::InProgress->value
				&& is_array($data) && in_array($data['hostCode'] ?? null, [
					Vibeoffice\SaveRecovery::PENDING_HOST_CODE, Vibeoffice\OpenFailureCode::SOURCE_CHANGED,
				], true))
			{
				$this->arResult['SAVE_RECOVERY_PENDING'] = true;
				$this->arResult['OPEN_AUTOMATIC_RETRY_URL'] = $this->arParams['OPEN_SAVE_RECOVERY_RETRY_URL']
					?? $this->arResult['OPEN_AUTOMATIC_RETRY_URL'];
				if ($this->shortLinkOpening !== null
					&& ($this->arParams['SHORT_LINK_MODE'] ?? null) === Disk\Controller\ShortLink::MODE_EDIT)
				{
					$this->arResult['OPEN_ADMISSION_RETRY_POST'] = $this->getShortLinkEditRetryPost();
					$operation = $this->arParams['OPENING_OPERATION'] ?? null;
					if ($operation instanceof Vibeoffice\OpeningOperation)
					{
						$scope = Vibeoffice\OpeningBudgetToken::shortLinkScope(
							(int)$this->shortLinkOpening->getExternalLink()->getId(),
							(int)CurrentUser::get()->getId(),
						);
						$this->arResult['OPEN_AUTOMATIC_RETRY_URL'] = (new Uri($this->shortLinkOpening->getCanonicalUrl()))
							->addParams([
								Vibeoffice\OpeningBudgetToken::QUERY_PARAMETER => (new Vibeoffice\OpeningBudgetToken())->issue(null, $scope, $operation),
							])->getUri()
						;
					}
				}
				break;
			}
		}
	}

	private function getShortLinkEditRetryPost(): ?array
	{
		if (
			$this->shortLinkOpening === null
			|| $this->arResult['EXTERNAL_LINK_MODE']
			|| $this->shortLinkOpening->allowsEditBySource()
		)
		{
			return null;
		}

		return [
			Disk\Controller\ShortLink::PARAM_CODE => $this->shortLinkOpening->getCode(),
			Disk\Controller\ShortLink::PARAM_OPERATION => Disk\Controller\ShortLink::OPERATION_MODE_TRANSITION,
			Disk\Controller\ShortLink::PARAM_REQUESTED_MODE => Disk\Controller\ShortLink::MODE_EDIT,
			'sessid' => bitrix_sessid(),
		];
	}

	/**
	 * Viewing a short opening is a continuation posted to its address: a GET there would choose the mode of the
	 * source again, the very edit that has just been refused.
	 *
	 * @return array{post?: array<string, string>}
	 */
	private function getShortLinkViewContinuation(): array
	{
		if ($this->shortLinkOpening === null)
		{
			return [];
		}

		return [
			'post' => [
				Disk\Controller\ShortLink::PARAM_CODE => $this->shortLinkOpening->getCode(),
				Disk\Controller\ShortLink::PARAM_OPERATION => Disk\Controller\ShortLink::OPERATION_CONTINUE,
				Disk\Controller\ShortLink::PARAM_REQUESTED_MODE => Disk\Controller\ShortLink::MODE_VIEW,
			],
		];
	}

	private function resolveOpenFailureRetryUrl(
		?string $capacityRetryTarget,
		bool $isCapacityFallback,
		mixed $recoveryRetryNonce = null,
	): ?string
	{
		if ($isCapacityFallback)
		{
			return $capacityRetryTarget;
		}

		$requestUri = $_SERVER['REQUEST_URI'] ?? null;
		if (!is_string($requestUri) || preg_match(self::SAME_PORTAL_PATH_PATTERN, $requestUri) !== 1)
		{
			return null;
		}

		$retryUri = (new Uri($requestUri))->deleteParams([
			'disk_vo_reopen',
			'openRecoveryRetry',
			Vibeoffice\OpeningBudgetToken::QUERY_PARAMETER,
		], true);
		if (is_string($recoveryRetryNonce) && preg_match('/\A[0-9a-f-]{36}\z/D', $recoveryRetryNonce) === 1)
		{
			$retryUri->addParams(['openRecoveryRetry' => $recoveryRetryNonce]);
		}

		return $retryUri->getUri();
	}

	/** @return array{url?: string, post?: array<string, string>} */
	private function getShortLinkOpenRetryContinuation(): array
	{
		$opening = $this->shortLinkOpening;
		$request = Application::getInstance()->getContext()->getRequest();
		$operation = $request->getPost(Disk\Controller\ShortLink::PARAM_OPERATION);
		$mode = $this->arParams['SHORT_LINK_MODE'] ?? null;
		if (
			$opening === null
			|| $request->getPost(Disk\Controller\ShortLink::PARAM_CODE) !== $opening->getCode()
			|| !in_array($operation, [
				Disk\Controller\ShortLink::OPERATION_CONTINUE, Disk\Controller\ShortLink::OPERATION_MODE_TRANSITION,
			], true)
			|| !in_array($mode, [Disk\Controller\ShortLink::MODE_VIEW, Disk\Controller\ShortLink::MODE_EDIT], true)
		)
		{
			return [];
		}

		$url = $opening->getCanonicalUrl();
		$retryUrl = $this->arResult['OPEN_RETRY_URL'] ?? null;
		if (is_string($retryUrl))
		{
			parse_str((string)parse_url($retryUrl, PHP_URL_QUERY), $retryQuery);
			$retryNonce = $retryQuery['openRecoveryRetry'] ?? null;
			if (is_string($retryNonce) && preg_match('/\A[0-9a-f-]{36}\z/D', $retryNonce) === 1)
			{
				$url = (new Uri($url))->addParams(['openRecoveryRetry' => $retryNonce])->getUri();
			}
		}

		return [
			'url' => $url,
			'post' => [
				Disk\Controller\ShortLink::PARAM_CODE => $opening->getCode(),
				Disk\Controller\ShortLink::PARAM_OPERATION => $operation,
				Disk\Controller\ShortLink::PARAM_REQUESTED_MODE => $mode,
			] + ($operation === Disk\Controller\ShortLink::OPERATION_MODE_TRANSITION
				? ['sessid' => bitrix_sessid()]
				: ['immediate_load' => 'Y']),
		];
	}

	private function initializeRecoveryNotice(): void
	{
		$this->arResult['RECOVERY_NOTICE_CONTEXT'] = null;
		$this->arResult['RECOVERY_NOTICE_EARLY_BOOTSTRAP'] = true;
	}

	private function renderOpenFailureScreen(?DocumentSession $session, string $kind, ?int $attemptedType = null): void
	{
		$this->prepareOpenFailureScreen($session, $kind, $attemptedType);
		$screen = $this->arResult['OPEN_FAILURE_SCREEN'];
		$this->includeComponentTemplate('open-error');
		if ($this->getTemplate()?->getFile() && Vibeoffice\OpenFailureScreen::isGeneric($screen))
		{
			$scope = $this->openObservationScope;
			$observedSession = $scope->documentSession ?? $session;
			$traceId = $screen['diagnostic']['traceId']
				?? ($scope->protocolContext ?? null)?->getTraceId()
				?? $this->arParams['OPEN_ERROR_TRACE_ID']
				?? Vibeoffice\Logging\DiagnosticContext::createTraceId()
			;
			Vibeoffice\Logging\LoggerProvider::get('disk.vibeoffice.open')->warning('vibeoffice open error screen', [
				'screen_kind' => $screen['kind'],
				'trace_id' => $traceId,
				'document_session_id' => $observedSession instanceof DocumentSession ? (int)$observedSession->getId() : null,
			]);
		}
	}

	/** Use the portal's converted representation only for a directly accessible current original. */
	private function getSavedVersionPreviewUrl(?DocumentSession $session): string
	{
		if (($this->arResult['EXTERNAL_LINK_MODE'] ?? false) || ($this->arParams['EXTERNAL_LINK_MODE'] ?? false)
			|| $session?->getVersionId() || $session?->getContext()?->getAttachedObjectId()
			|| $session?->getContext()?->getExternalLink() || !(int)CurrentUser::get()->getId())
		{
			return '';
		}
		$file = $session?->getFile() ?? ($this->arParams['SAVED_VERSION_PREVIEW_FILE'] ?? null);
		if (!$file instanceof Disk\File || $file->isDeleted() || $file->isLink())
		{
			return '';
		}
		$securityContext = $file->getStorage()?->getCurrentUserSecurityContext();
		if (!$securityContext || !$file->canRead($securityContext) || !$file->canDownload($securityContext))
		{
			return '';
		}
		$viewId = (int)$file->getView()->getId();
		if ($viewId <= 0 || $viewId === (int)$file->getFileId())
		{
			return '';
		}

		return (string)$this->getUrlManager()->getUrlForShowView($file);
	}

	private function prepareOpenFailureScreen(?DocumentSession $session, string $kind, ?int $attemptedType = null): void
	{
		if ($kind === 'not-found')
		{
			$this->arResult['RECOVERY_NOTICE_CONTEXT'] = null;
		}
		$failureKind = $this->arResult['OPEN_FAILURE_KIND'] ?? null;
		if ($kind === 'cloud-error' && ($this->arParams['TEMPLATE'] ?? null) === 'cloud-error'
			&& in_array($this->arParams['OPEN_FAILURE_KIND'] ?? null, [
				'closed_outcome_unknown', 'historical_close_unproven', 'open_operation_expired',
			], true))
		{
			$failureKind = $this->arParams['OPEN_FAILURE_KIND'];
		}
		$screen = Vibeoffice\OpenFailureScreen::forKind(
			$kind,
			$failureKind,
			$attemptedType !== null ? $attemptedType === DocumentSession::TYPE_EDIT : ($session?->isEdit() ?? false),
		);
		$selection = $session ? Vibeoffice\OpenRoutePolicy::selectSession($session) : null;
		$source = $selection ? ($selection['version'] ?? $selection['file']) : null;
		if ($screen['fileName'] && $source)
		{
			$screen['name'] = (string)$source->getName();
		}
		if ($kind === 'connecting')
		{
			$screen['name'] = (string)($this->arParams['CONNECTING_FILE_NAME'] ?? '');
		}
		if ($screen['fileSize'] && $source)
		{
			$screen['size'] = (string)CFile::FormatSize($source->getSize());
		}
		$shortLinkRetry = null;
		if (
			in_array($this->arResult['OPEN_FAILURE_KIND'] ?? null, [
				Vibeoffice\SessionRegistry::ERROR_CODE_OPEN_UNRESOLVED,
				'connection_binding_pending',
				Vibeoffice\SessionRegistry::ERROR_CODE_OPEN_SEALED,
				'open_operation_expired',
			], true)
			&& $this->shortLinkOpening !== null
			&& Application::getInstance()->getContext()->getRequest()->isPost()
		)
		{
			$shortLinkRetry = $this->getShortLinkOpenRetryContinuation();
		}

		$diagnostic = $this->arResult['OPEN_ADMISSION_FAILURE'] ?? $this->arParams['OPEN_ADMISSION_FAILURE'] ?? null;
		if ($diagnostic !== null)
		{
			$screen['diagnostic'] = $diagnostic;
			if (Vibeoffice\OpenFailureScreen::isGeneric($screen) && $kind === 'cloud-error')
			{
				$screen['actions'] = ['retry', 'view', 'return'];
			}
		}
		$screen['allowedActions'] = [];
		$recoveryFailure = in_array($failureKind, [
			'save_refused', 'closed_outcome_unknown', 'historical_close_unproven',
		], true);
		$savedPreview = $recoveryFailure ? $this->getSavedVersionPreviewUrl($session) : '';
		foreach ($screen['actions'] as $action)
		{
			if ($action === 'confirm')
			{
				$form = $this->arParams['CLOSED_OUTCOME_CONFIRMATION'] ?? [];
				$url = $form['url'] ?? null;
				$post = $form['post'] ?? null;
				if (is_array($post) && is_string($url) && preg_match(self::SAME_PORTAL_PATH_PATTERN, $url) === 1
					&& !($this->arParams['EXTERNAL_LINK_MODE'] ?? false) && !($this->arResult['EXTERNAL_LINK_MODE'] ?? false)
					&& is_string($post['closedOutcomeToken'] ?? null) && $post['closedOutcomeToken'] !== ''
					&& is_string($post['sessid'] ?? null) && $post['sessid'] !== '')
				{
					$screen['allowedActions'][] = [
						'type' => 'confirm',
						'label' => 'DISK_FILE_EDITOR_VIBEOFFICE_CLOSED_OUTCOME_CONFIRM',
						'url' => $url,
						'post' => ['closedOutcomeToken' => $post['closedOutcomeToken'], 'sessid' => $post['sessid']],
					];
				}
				continue;
			}
			$url = match ($action)
			{
				'saved-view' => $savedPreview,
				'download' => $kind === 'connecting'
					? (string)($this->arParams['CONNECTING_DOWNLOAD_URL'] ?? '')
					: ($session && $source ? $this->getLinkToDownload(
						$session, ($this->arResult['VO_OPEN_REFUSAL']['CAPACITY_FALLBACK'] ?? false) === true,
					) : ''),
				'view' => $savedPreview !== '' ? '' : ($this->arParams['OPEN_ADMISSION_VIEW_URL']
					?? ($session ? $this->shortLinkOpening?->getCanonicalUrl()
						?? (string)$this->getLinkToView($session, exactlyView: true) : '')),
				'return' => $recoveryFailure ? $this->getOpenFailureReturnUrl($session) : $this->getSafeReturnUrl(),
				'retry' => $shortLinkRetry === null
					? (string)($this->arResult['OPEN_RETRY_URL'] ?? '')
					: ($shortLinkRetry['url'] ?? '')
				,
				default => '',
			};
			if ($url !== '' && preg_match(self::SAME_PORTAL_PATH_PATTERN, $url) === 1)
			{
				$retryPost = $shortLinkRetry['post'] ?? ($url === ($this->arResult['CAPACITY_RETRY_URL'] ?? null)
					? ($this->arResult['CAPACITY_RETRY_POST'] ?? null)
					: ($screen['kind'] === 'pull-timeout' ? ($this->arResult['PULL_RETRY_POST'] ?? null) : null)
				);
				$retryPost ??= $this->arParams['OPEN_ADMISSION_RETRY_POST'] ?? null;
				$screen['allowedActions'][] = [
					'type' => $action,
					'label' => match ($action)
					{
						'download' => 'DISK_FILE_EDITOR_VIBEOFFICE_LARGE_FILE_DOWNLOAD',
						'view' => $recoveryFailure || $kind === 'historical-confirmation-unavailable'
							? 'DISK_FILE_EDITOR_VIBEOFFICE_SAVED_VERSION_VIEW'
							: 'DISK_FILE_EDITOR_VIBEOFFICE_FILETYPE_VIEW',
						'saved-view' => 'DISK_FILE_EDITOR_VIBEOFFICE_SAVED_VERSION_VIEW',
						'return' => $recoveryFailure
							? 'DISK_FILE_EDITOR_VIBEOFFICE_RETURN_TO_FILE'
							: 'DISK_FILE_EDITOR_VIBEOFFICE_OPEN_OTHER_RETURN',
						'retry' => in_array($screen['kind'], ['no-capacity', 'pull-timeout'], true)
							? 'DISK_FILE_EDITOR_VIBEOFFICE_NO_CAPACITY_RETRY'
							: 'DISK_FILE_EDITOR_VIBEOFFICE_OPEN_EXPIRED_RETRY',
					},
					'url' => $url,
				] + match ($action)
				{
					'view' => isset($this->arParams['OPEN_ADMISSION_VIEW_POST'])
						? ['post' => $this->arParams['OPEN_ADMISSION_VIEW_POST']]
						: $this->getShortLinkViewContinuation(),
					'retry' => $retryPost === null ? [] : ['post' => $retryPost],
					default => [],
				};
			}
		}
		if ($screen['kind'] === 'cloud-error' && isset($screen['reasonLabel']))
		{
			$screen['reason'] = (string)($this->arResult['SAVE_REFUSAL_REASON'] ?? '');
		}
		if ($screen['kind'] === 'limit-exceeded')
		{
			$screen['limit'] = (int)($this->arResult['LIMIT']['VALUE'] ?? 0);
		}
		$this->arResult['OPEN_FAILURE_SCREEN'] = $screen;

		// Keep the existing templates functional until the shared renderer replaces them.
		$this->arResult['VO_OPEN_REFUSAL'] = array_replace(
			$this->arResult['VO_OPEN_REFUSAL'] ?? [], ['VIEW_ONLY_BY_FORMAT' => false],
		);
		$this->arResult['OBJECT'] = [
			'NAME' => $screen['name'] ?? '',
			'SIZE_READABLE' => $screen['size'] ?? '',
		];
		$this->arResult['OPEN_REFUSAL_VIEW_URL'] = '';
		$this->arResult['LINK_TO_RETURN'] = '';
		$this->arResult['LINK_TO_DOWNLOAD'] = '';
		foreach ($screen['allowedActions'] as $action)
		{
			match ($action['type'])
			{
				'download' => $this->arResult['LINK_TO_DOWNLOAD'] = $action['url'],
				'view' => $this->arResult['OPEN_REFUSAL_VIEW_URL'] = $action['url'],
				'return' => $this->arResult['LINK_TO_RETURN'] = $action['url'],
				default => null,
			};
		}
		$this->arResult['CAN_DOWNLOAD'] = $this->arResult['LINK_TO_DOWNLOAD'] !== '';
	}

	private function shouldReleaseAfterOpenFailure(string $template, array $errors): bool
	{
		if ($template === 'saving')
		{
			return false;
		}

		foreach ($errors as $error)
		{
			if (Vibeoffice\OpenFailureCode::tryFrom((string)$error->getCode())?->releasesEditSlot())
			{
				return true;
			}
		}

		return $this->hasTerminalHostOpenFailure($errors);
	}

	private function hasTerminalHostOpenFailure(array $errors): bool
	{
		foreach ($errors as $error)
		{
			if (in_array((string)$error->getCode(), self::TERMINAL_HOST_OPEN_FAILURE_CODES, true))
			{
				return true;
			}
		}

		return false;
	}

	private function getOpenFailureReturnUrl(?DocumentSession $session): string
	{
		$file = $session?->getFile() ?? ($this->arParams['SAVED_VERSION_PREVIEW_FILE'] ?? null);
		if (!$file instanceof Disk\File || $file->isDeleted() || $file->isLink()
			|| ($this->arResult['EXTERNAL_LINK_MODE'] ?? false) || ($this->arParams['EXTERNAL_LINK_MODE'] ?? false)
			|| (int)CurrentUser::get()->getId() <= 0)
		{
			return '';
		}
		$securityContext = $file->getStorage()?->getCurrentUserSecurityContext();

		return $securityContext && $file->canRead($securityContext)
			? (string)$this->getUrlManager()->getPathFileDetail($file)
			: ''
		;
	}

	private function getSafeReturnUrl(): string
	{
		if (($this->arResult['EXTERNAL_LINK_MODE'] ?? false) || ($this->arParams['EXTERNAL_LINK_MODE'] ?? false))
		{
			return '';
		}

		$userId = (int)CurrentUser::get()->getId();
		if ($userId <= 0)
		{
			return '';
		}
		$storage = Driver::getInstance()->getStorageByUserId($userId);
		$root = $storage?->getRootObject();
		if (!$root || !$root->canRead($storage->getCurrentUserSecurityContext()))
		{
			return '';
		}
		$url = (string)Driver::getInstance()->getUrlManager()->getUrlForUserDisk($userId);

		return preg_match(self::SAME_PORTAL_PATH_PATTERN, $url) === 1 ? $url : '';
	}

	private function isViewOnlyByFormat(DocumentSession $session): bool
	{
		$selection = Vibeoffice\OpenRoutePolicy::selectSession($session);

		return $session->isView() && ($selection === null || !$selection['editable']);
	}

	private function releaseFailedEditSession(DocumentSession $session, bool $removeLocalSession = false): void
	{
		if ((!$session->isEdit() && !$removeLocalSession)
			|| $session->getService() !== Disk\Document\Models\DocumentService::Vibeoffice
			|| !$session->getId())
		{
			return;
		}
		if ($this->arResult['EXTERNAL_LINK_MODE'] ?? false)
		{
			// Public sessions belong to the guest (-1) or to the temporary DocumentEditorUser.
			// The link id in the session context, rather than its user id, identifies this channel.
			// A revoked link may no longer load, but its refused edit slot still must be released.
			if (!$session->getContext()?->getExternalLinkId())
			{
				return;
			}
		}
		elseif ((int)$session->getUserId() !== (int)CurrentUser::get()->getId())
		{
			return;
		}
		(new Vibeoffice\TerminalSessionFinalizer())->releaseRefusedEditSession($session, $removeLocalSession);
	}

	private function deactivateFailedViewSession(DocumentSession $session): void
	{
		if (!$session->isView()
			|| $session->getService() !== Disk\Document\Models\DocumentService::Vibeoffice
			|| !$session->getId())
		{
			return;
		}
		if ($this->arResult['EXTERNAL_LINK_MODE'] ?? false)
		{
			if (!$session->getContext()?->getExternalLinkId())
			{
				return;
			}
		}
		elseif ((int)$session->getUserId() !== (int)CurrentUser::get()->getId())
		{
			return;
		}
		(new Vibeoffice\TerminalSessionFinalizer())->deactivateIdleViewSession($session);
	}

	private function findSavedRefusalReason(DocumentSession $session): ?string
	{
		return Vibeoffice\Webhook\DeliveryTable::findLatestSafeRefusalReason(
			Vibeoffice\HostDocumentKey::resolve($session),
		);
	}

	/** @param \Bitrix\Main\Error[] $errors */
	private function resolveOpenRetryDelay(array $errors): int
	{
		foreach ($errors as $error)
		{
			if ($error->getCode() !== Vibeoffice\OpenFailureCode::InProgress->value)
			{
				continue;
			}

			$data = $error->getCustomData();
			$retryAfter = is_array($data) ? ($data['retryAfter'] ?? null) : null;

			return is_int($retryAfter) && $retryAfter >= 1 && $retryAfter <= 5 ? $retryAfter : 2;
		}

		return 0;
	}

	/**
	 * A short opening is resolved again before the config: the link, its file and revision, the confirmed
	 * password, the mode the opening was allowed and the effective right of an employee. A stale opening is
	 * refused.
	 */
	private function guardShortLinkOpening(DocumentSession $documentSession): bool
	{
		$opening = $this->arParams['SHORT_LINK_OPENING'] ?? null;
		if (!$opening instanceof ShortLinkOpening)
		{
			return true;
		}

		$this->shortLinkOpening = $opening->revalidateForEditor(
			$documentSession,
			$this->arParams['SHORT_LINK_MODE'] ?? null,
			(bool)$this->arResult['EXTERNAL_LINK_MODE'],
			onRefusal: function (string $reason): void {
				$refusal = Vibeoffice\Logging\OpenRefusalReason::tryFrom($reason);
				if ($refusal !== null)
				{
					Disk\Controller\Vibeoffice::observeOpenRefusal($this->openObservationScope, $refusal);
				}
			},
		);

		return $this->shortLinkOpening !== null;
	}

	private function isSignPlaceholdersEnabled(): bool
	{
		$request = Application::getInstance()->getContext()->getRequest();
		if ($request->get('signPlaceholders') !== 'Y')
		{
			return false;
		}

		return Loader::includeModule('sign');
	}

	private function getOpeningNoticeCode(): ?string
	{
		$code = $this->arParams['OPENING_NOTICE_CODE'] ?? null;

		return in_array($code, self::OPENING_NOTICE_CODES, true) ? $code : null;
	}

	/**
	 * The address the reader moves to editing by. Only a path of this very portal is kept: an address
	 * naming a host of its own would turn the button of the editor into an open redirect.
	 */
	private function getLinkToEdit(): string
	{
		$link = $this->arParams['LINK_TO_EDIT'] ?? null;
		if (!is_string($link) || preg_match(self::SAME_PORTAL_PATH_PATTERN, $link) !== 1)
		{
			return '';
		}

		return $link;
	}
}
