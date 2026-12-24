<?php

namespace Bitrix\Disk\Controller;

use Bitrix\Disk;
use Bitrix\Disk\Document;
use Bitrix\Disk\Document\Models;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\OnlyOffice\Clients\CommandService\CommandServiceClientFactory;
use Bitrix\Disk\Document\OnlyOffice\OnlyOfficeHandler;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Enum\WriteOperationContext;
use Bitrix\Disk\Internal\Service\OnlyOffice\Save\DocumentChannelReporter;
use Bitrix\Disk\Internal\Service\OnlyOffice\Save\DocumentSaveService;
use Bitrix\Disk\Internal\Service\OnlyOffice\Save\KeptDocumentRecovery;
use Bitrix\Disk\Internal\Service\OnlyOffice\Save\RevokedOnKeyCheck;
use Bitrix\Disk\Internal\Service\OnlyOffice\Save\TerminatedSessionCleaner;
use Bitrix\Disk\Internal\Service\OnlyOffice\Save\SaveFailureCategory;
use Bitrix\Disk\Internal\Service\OnlyOffice\Save\SaveTimingConfig;
use Bitrix\Disk\Internal\Service\OnlyOffice\Save\SavingMarker;
use Bitrix\Disk\Internal\Service\OnlyOffice\Save\SessionReportBuilder;
use Bitrix\Disk\Internal\Service\Rights\RightsRevokeSessionTerminator;
use Bitrix\Disk\Internal\Service\Trash\TrashSessionTerminator;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkUrl;
use Bitrix\Disk\Internal\Service\DocumentHeader\RenameService;
use Bitrix\Disk\Internals\Engine;
use Bitrix\Disk\Public\Service\Restrictions\WriteErrorTransportMap;
use Bitrix\Disk\User;
use Bitrix\Main\Analytics\AnalyticsEvent;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\ActionFilter\ContentType;
use Bitrix\Main\Engine\ActionFilter\Csrf;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\JsonPayload;
use Bitrix\Main\Engine\Response;
use Bitrix\Main\Engine\Router;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Error;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Request;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Uri;
use Bitrix\Ui;
use Psr\Log\LoggerInterface;

final class OnlyOffice extends Engine\Controller
{
	/**
	 * The person had the editing on the key taken away and has not got it back: no row of the person on that
	 * key recovers or goes on.
	 */
	public const ERROR_CODE_REVOKED_ON_KEY = 'revoked_on_key';

	/**
	 * Document is being edited.
	 * @var int
	 */
	protected const STATUS_IS_BEING_EDITED = 1;
	/**
	 * Document is ready for saving.
	 * @var int
	 */
	protected const STATUS_IS_READY_FOR_SAVE = 2;
	/**
	 * Document saving error has occurred.
	 * @var int
	 */
	protected const STATUS_ERROR_WHILE_SAVING = 3;
	/**
	 * Document is closed with no changes.
	 * @var int
	 */
	protected const STATUS_CLOSE_WITHOUT_CHANGES = 4;
	/**
	 * Document is being edited, but the current document state is saved.
	 * @var int
	 */
	protected const STATUS_FORCE_SAVE = 6;
	/**
	 * Error has occurred while force saving the document.
	 * @var int
	 */
	protected const STATUS_ERROR_WHILE_FORCE_SAVING = 7;

	/** The editor answered with an error, or warned about changes it could not confirm. */
	private const REASON_EDITOR_FAILURE = 'editor_failure';
	/** The page closed on a save the editor never confirmed. */
	private const REASON_SAVE_UNCONFIRMED = 'save_unconfirmed';
	private const EDITOR_FAILURE_REASONS = [self::REASON_EDITOR_FAILURE, self::REASON_SAVE_UNCONFIRMED];
	private const ERROR_INVALID_REASON = 'INVALID_REASON';
	private const EDITOR_MESSAGE_LIMIT = 500;

	protected const ACTION_TYPE_DISCONNECT = 0;
	protected const ACTION_TYPE_CONNECT = 1;
	protected const ACTION_TYPE_FORCE_SAVE = 2;

	/**
	 * Answer of the callback that closes the request. The document server hands the document over
	 * once more for every other answer, so this one is also the only way to stop it asking.
	 * @var int
	 */
	protected const CALLBACK_ERROR_NONE = 0;
	/**
	 * Answer of the callback for a save that stored nothing. The document server keeps the
	 * document on its side instead of dropping it as saved, and hands it over again.
	 * @var int
	 */
	protected const CALLBACK_ERROR_SAVE_FAILED = 1;

	protected UnifiedLinkAccessService $unifiedLinkAccessService;
	protected UnifiedLinkUrl $unifiedLinkUrl;
	/** @var array */
	protected $documentSessions;
	private $addExtendedErrorInfo = false;
	private ?array $signedCallbackFields = null;
	/**
	 * A save the callback asked for left no new version behind: the write node refused it, or the
	 * document could not be downloaded. Neither the answer nor the stored state may report such a
	 * save as done.
	 */
	private bool $saveFailed = false;
	/**
	 * The write node refused the very bytes the document server holds, and would refuse them again:
	 * a format the portal forbids, or any other verdict {@see WriteErrorTransportMap} names as
	 * final. Nothing is stored under such a refusal either, so it never travels alone - it only
	 * tells apart a save that may yet succeed from one that may not.
	 */
	private bool $retryIsPointless = false;
	/**
	 * The ended sessions - terminated or waiting for their drop - of the people of the callback on its key,
	 * by the user: whether the editing of a person was taken away is told by them alone, and nobody is bound
	 * to one of them.
	 * @var array<int, DocumentSession[]>
	 */
	private array $terminatedSessionsByUser = [];
	/**
	 * The sessions not ended of the people of the callback on its key, by the user: a person may have one of the
	 * portal and one of a public link, and may edit if either lets him.
	 * @var array<int, DocumentSession[]>
	 */
	private array $liveSessionsByUser = [];

	public function __construct(?Request $request = null)
	{
		parent::__construct($request);

		$serviceLocator = ServiceLocator::getInstance();
		$this->unifiedLinkAccessService = $serviceLocator->get(UnifiedLinkAccessService::class);
		$this->unifiedLinkUrl = $serviceLocator->get(UnifiedLinkUrl::class);
	}

	public function getAutoWiredParameters()
	{
		return [
			new ExactParameter(
				DocumentSession::class,
				'documentSession',
				function($className, $documentSessionHash, $documentSessionId = null) {
					// A request naming its session by id (the view of a participant going to edit) gets only
					// that row; the callback of the editor server names none and works on the key as a whole.
					$liveSession = DocumentSession::load(DocumentSession::narrowFilterToRequestedId([
						'=EXTERNAL_HASH' => $documentSessionHash,
						'!@STATUS' => Models\DocumentSessionTable::TERMINAL_STATUSES,
					], $documentSessionId));
					if ($liveSession)
					{
						return $liveSession;
					}

					// A session waiting for its drop after a revoke of rights neither saves nor downloads the document,
					// and while one is on the key, nothing else stands for it, whether the file is in the trash or not.
					$dropPendingSession = DocumentSession::load(DocumentSession::narrowFilterToRequestedId([
						'=EXTERNAL_HASH' => $documentSessionHash,
						'=STATUS' => DocumentSession::STATUS_DROP_PENDING,
					], $documentSessionId));
					if ($dropPendingSession)
					{
						return null;
					}

					// A terminated session stands for the key only when nothing else is left on it:
					// the final callback of the editor server has to find it.
					$terminatedSession = DocumentSession::load(DocumentSession::narrowFilterToRequestedId([
						'=EXTERNAL_HASH' => $documentSessionHash,
						'=STATUS' => DocumentSession::STATUS_TERMINATED,
					], $documentSessionId));

					// The editors of a file the trash ended keep the right to save: the final save of the key is written
					// while its drop waits as well.
					$endedSession = $terminatedSession ?? DocumentSession::load(
						DocumentSession::narrowFilterToRequestedId([
							'=EXTERNAL_HASH' => $documentSessionHash,
							'=STATUS' => DocumentSession::STATUS_DROP_PENDING_KEEPS_SAVE,
						], $documentSessionId),
					);

					// An ended record may outlive its file deleted for good: a failed drop brings it back while the
					// open transaction of the deletion has already taken the sessions of the file.
					return $endedSession?->getFile() !== null ? $endedSession : null;
				}
			),
			new ExactParameter(
				DocumentSession::class,
				'sessionToDownload',
				fn($className, $documentSessionHash) => DocumentSession::load([
					'=EXTERNAL_HASH' => $documentSessionHash,
					'!@STATUS' => Models\DocumentSessionTable::TERMINAL_STATUSES,
				]),
			),
		];
	}

	protected function getDefaultPreFilters()
	{
		$defaultPreFilters = parent::getDefaultPreFilters();
		$defaultPreFilters[] = new Document\OnlyOffice\Filters\OnlyOfficeEnabled();

		return $defaultPreFilters;
	}

	public function configureActions()
	{
		$openDocumentFilters = [
			'-prefilters' => [Csrf::class, Document\OnlyOffice\Filters\OnlyOfficeEnabled::class],
			'+prefilters' => [new Document\OnlyOffice\Filters\OnlyOfficeEnabled(allowVibeofficeOpen: true)],
		];

		return [
			'handleEndOfTrialFeature' => [
				'+prefilters' => [
					new CloseSession(),
				],
			],
			'loadDocumentEditor' => $openDocumentFilters,
			'loadCreateDocumentEditor' => [
				'-prefilters' => [Csrf::class],
			],
			'createDocument' => [
				'-prefilters' => [Csrf::class],
			],
			'loadDocumentViewer' => $openDocumentFilters,
			'loadDocumentEditorByViewSession' => [
				'-prefilters' => $openDocumentFilters['-prefilters'],
				'+prefilters' => [
					new Document\OnlyOffice\Filters\OnlyOfficeEnabled(allowVibeofficeOpen: true),
					(new Document\OnlyOffice\Filters\DocumentSessionCheck())
						->enableOwnerCheck()
						->enableHashCheck(function(){
							return Context::getCurrent()->getRequest()->get('documentSessionHash');
						})
					,
				],
			],
			'renameDocument' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
					new ContentType([ContentType::JSON]),
					(new Document\OnlyOffice\Filters\DocumentSessionCheck())
						->enableOwnerCheck()
						->enableHashCheck(function(){
							return (new JsonPayload())->getData()['documentSessionHash'];
						})
					,
				],
			],
			'endSession' => [
				'-prefilters' => [Document\OnlyOffice\Filters\OnlyOfficeEnabled::class],
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
					new ContentType([ContentType::JSON]),
					new Document\OnlyOffice\Filters\OnlyOfficeEnabled(vibeofficeSessionParameter: 'session'),
					(new Document\OnlyOffice\Filters\DocumentSessionCheck())
						->enableOwnerCheck()
						->enableHashCheck(function(){
							return (new JsonPayload())->getData()['documentSessionHash'];
						})
					,
				],
			],
			'reportEditorFailure' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
					new ContentType([ContentType::JSON]),
					(new Document\OnlyOffice\Filters\DocumentSessionCheck())
						->enableOwnerCheck()
						->enableHashCheck(function(){
							return (new JsonPayload())->getData()['documentSessionHash'];
						})
					,
				],
			],
			'continueWithNewSession' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
					new ContentType([ContentType::JSON]),
					(new Document\OnlyOffice\Filters\DocumentSessionCheck())
						->enableOwnerCheck()
						->enableHashCheck(function(){
							return (new JsonPayload())->getData()['documentSessionHash'];
						})
					,
				],
			],
			'recoverSessionWithBrokenFile' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
					new ContentType([ContentType::JSON]),
					(new Document\OnlyOffice\Filters\DocumentSessionCheck())
						->enableOwnerCheck()
						->enableHashCheck(function(){
							return (new JsonPayload())->getData()['documentSessionHash'];
						})
					,
				],
			],
			'handleOnlyOffice' => [
				'prefilters' => [
					new Document\OnlyOffice\Filters\OnlyOfficeEnabled(),
					new ContentType([ContentType::JSON]),
					new Document\OnlyOffice\Filters\Authorization(
						ServiceLocator::getInstance()->get('disk.onlyofficeConfiguration')->getSecretKey(),
						receiveSignedCallbackFields: function (array $fields): void {
							$this->signedCallbackFields = $fields;
						},
					),
				],
			],
			'download' => [
				'prefilters' => [
					new Document\OnlyOffice\Filters\OnlyOfficeEnabled(),
					new Document\OnlyOffice\Filters\Authorization(
						ServiceLocator::getInstance()->get('disk.onlyofficeConfiguration')->getSecretKey(),
						[
							'documentSessionHash',
						]
					),
				],
			],
		];
	}

	public function handleEndOfTrialFeatureAction(): void
	{
		Disk\UserConfiguration::resetDocumentServiceCode();

		$bitrix24Scenario = new Document\OnlyOffice\Bitrix24Scenario();
		if ($bitrix24Scenario->isTrialEnded() && !$bitrix24Scenario->canUseView())
		{
			$documentHandlersManager = Driver::getInstance()->getDocumentHandlersManager();
			$defaultHandlerForView = $documentHandlersManager->getDefaultHandlerForView();
			if (
				$defaultHandlerForView instanceof Document\OnlyOffice\OnlyOfficeHandler
				&& !Document\Vibeoffice\Feature::servesPortalEditing()
			)
			{
				Disk\Configuration::setDefaultViewerService(Document\BitrixHandler::getCode());
			}
		}
	}

	public function handleTrialFeatureActivationAction(): void
	{
		$trialFeatureInfo = Disk\Integration\Bitrix24Manager::getTrialFeatureInfo('disk_onlyoffice_edit');
		if (!$trialFeatureInfo)
		{
			return;
		}

		['startDate' => $startDate, 'tillDate' => $tillDate] = $trialFeatureInfo;
		$startDateTime = new DateTime($startDate, \DateTime::ISO8601);
		$tillDate = new Date($tillDate, \DateTime::ISO8601);
		$now = new DateTime();
		$secondsAfterActivation = $now->getTimestamp() - $startDateTime->getTimestamp();
		if ($secondsAfterActivation > 12*3600)
		{
			return;
		}

		$value = Option::get(Driver::INTERNAL_MODULE_ID, 'posted_message_after_onlyoffice_feature_trial', 'N');
		if ($value === 'Y')
		{
			return;
		}

		$imManager = new Disk\Integration\ImManager();
		$fromUserId = $this->getCurrentUser()->getId();

		$imManager->sendMessageToGeneralChat(
			$fromUserId,
			[
				'MESSAGE' => $this->generateMessageToChat($fromUserId, $tillDate),
				'SYSTEM' => 'Y',
			]
		);

		Option::set(Driver::INTERNAL_MODULE_ID, 'posted_message_after_onlyoffice_feature_trial', 'Y');
	}

	private function generateMessageToChat(int $fromUserId, Date $tillDate): string
	{
		$userModel = User::getById($fromUserId);
		if ($userModel && $userModel->getPersonalGender() === 'F')
		{
			return Loc::getMessage('DISK_ONLYOFFICE_MSG_TO_GENERAL_CHAT_AFTER_DEMO_FEATURE_F', [
				'#USER#' => "[USER={$fromUserId}][/USER]",
				'#TRIAL_PERIOD_END_DATE#' => $tillDate->toString(),
				'#HELPDESK_LINK#' => Ui\Util::getArticleUrlByCode(13663816),
			]);
		}

		return Loc::getMessage('DISK_ONLYOFFICE_MSG_TO_GENERAL_CHAT_AFTER_DEMO_FEATURE_M', [
			'#USER#' => "[USER={$fromUserId}][/USER]",
			'#TRIAL_PERIOD_END_DATE#' => $tillDate->toString(),
			'#HELPDESK_LINK#' => Ui\Util::getArticleUrlByCode(13663816),
		]);
	}

	/**
	 * The rename requested by the editor interface and the one requested by the header are the same
	 * operation, so both go through {@see RenameService} - including its rule that the right on the
	 * object decides, not the kind of the session.
	 */
	public function renameDocumentAction(
		Models\DocumentSession $documentSession,
		CurrentUser $currentUser,
		RenameService $renameService,
		string $newName,
	): ?array
	{
		$result = $renameService->rename($documentSession, $newName, (int)$currentUser->getId());
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return [
			'file' => [
				'name' => $result->getData()['name'],
			],
		];
	}

	public function recoverSessionWithBrokenFileAction(Models\DocumentSession $session): ?array
	{
		if ($session->isTerminated())
		{
			$this->addError(new Error("Session {$session->getId()} is terminated."));

			return null;
		}

		if ($this->isRevokedOnKey($session) || $this->isEditingOfFileInTrash($session))
		{
			return null;
		}

		$documentInfo = $session->getInfo();
		if (!$documentInfo)
		{
			$this->addError(new Error("Session {$session->getId()} doesn't have info."));

			return null;
		}

		// A key kept after a rejected save or an interrupted session is exactly the key the user comes
		// back to with a broken file: the editing behind it is over, but the document is still its own.
		if ($documentInfo->isFinished() && !$documentInfo->keepsOnlyOfficeEditorContent())
		{
			$this->addError(new Error("Session {$session->getId()} is already finished."));

			return null;
		}

		$session->setAsBroken();
		Models\DocumentSessionTable::markAsBrokenByHash($session->getExternalHash());

		return [
			'link' => $this->getRestoreLink($session),
		];
	}

	public function continueWithNewSessionAction(Models\DocumentSession $session, bool $force = false): ?array
	{
		if ($session->isTerminated())
		{
			$this->addError(new Error("Session {$session->getId()} is terminated."));

			return null;
		}

		if ($this->isRevokedOnKey($session) || $this->isEditingOfFileInTrash($session))
		{
			return null;
		}

		$documentInfo = $session->getInfo();
		if (!$documentInfo)
		{
			$this->addError(new Error("Session {$session->getId()} doesn't have info."));

			return null;
		}

		if (!$force && !$documentInfo->isFinished())
		{
			$this->addError(new Error("Session {$session->getId()} in status {$documentInfo->getContentStatus()}"));

			return null;
		}

		// The editor server keeps the document of a rejected save and of an interrupted session under the
		// key it knows. A new key would open the copy Disk holds - the one without the lost editing.
		// Both of those statuses are finished ones, so the order against $force decides nothing: $force
		// only lets an unfinished session through, and an unfinished session has no kept key to come back to.
		if ($documentInfo->keepsOnlyOfficeEditorContent())
		{
			return $this->makeSessionAnswer($session);
		}

		$file = $session->getFile();
		if ($file && Driver::getInstance()->getDocumentHandlersManager()->shouldOpenOnlyOfficeFileInVibeoffice($file))
		{
			if (!$documentInfo->isFinished())
			{
				$this->addError(new Error("Session {$session->getId()} in status {$documentInfo->getContentStatus()}"));

				return null;
			}

			return $this->makeSessionAnswer($session, $this->getRestoreLink($session));
		}

		$newSession = $session->cloneWithNewHash($session->getUserId());
		if (!$newSession)
		{
			$this->addErrors($session->getErrors());

			return null;
		}

		return $this->makeSessionAnswer($newSession);
	}

	/**
	 * Refuses a person whose editing on the key was taken away, whichever row of the key the request comes
	 * with: an inactive row left from an earlier opening must not break the key of the coauthors or open a new one.
	 */
	private function isRevokedOnKey(Models\DocumentSession $session): bool
	{
		$isRevoked = ServiceLocator::getInstance()
			->get(RevokedOnKeyCheck::class)
			->isRevokedOnKey($session->getExternalHash(), (int)$session->getUserId())
		;
		if ($isRevoked)
		{
			$this->addError(new Error(
				"Session {$session->getId()} belongs to a person whose editing of the key was taken away.",
				self::ERROR_CODE_REVOKED_ON_KEY,
			));
		}

		return $isRevoked;
	}

	/**
	 * Refuses the editing of a file in the trash can by a session of it: the owner and the editors keep their rights
	 * on such a file, so the rights alone would open again the editing the deletion ended.
	 */
	private function isEditingOfFileInTrash(Models\DocumentSession $session): bool
	{
		$isInTrash = $session->isEdit() && $this->isInTrash($session->getFile());
		if ($isInTrash)
		{
			$this->addError(new Error("Session {$session->getId()} belongs to a file in the trash can."));
		}

		return $isInTrash;
	}

	/**
	 * The trash can keeps the rights of the owner and of the editors, so a check of the rights does not tell a file
	 * in it from a live one. A link is judged by its original: the editor opens the original.
	 */
	private function isInTrash(?Disk\File $file): bool
	{
		$realObject = $file?->getRealObject();

		return $realObject instanceof Disk\BaseObject && $realObject->isDeleted();
	}


	private function getRestoreLink(Models\DocumentSession $session): Uri
	{
		return (new DocumentService())->getActionUri('restoreDocumentInteraction', [
			'documentSessionHash' => $session->getExternalHash(),
			'documentSessionId' => $session->getId(),
		]);
	}

	private function makeSessionAnswer(Models\DocumentSession $session, ?Uri $link = null): array
	{
		/** @see \DiskFileEditorOnlyOfficeController::getSliderContentAction */
		$link ??= UrlManager::getInstance()->create('getSliderContent', [
			'c' => 'bitrix:disk.file.editor-onlyoffice',
			'mode' => Router::COMPONENT_MODE_AJAX,
			'documentSessionId' => $session->getId(),
			'documentSessionHash' => $session->getExternalHash(),
		]);

		return [
			'documentSession' => [
				'id' => $session->getId(),
				'hash' => $session->getExternalHash(),
				'link' => $link,
			],
		];
	}

	/**
	 * Takes the word of the page that the editor is in trouble, and only writes it down.
	 *
	 * The page sees what the portal never does: the editor answering with an error, or a save the editor
	 * confirmed to nobody. Nothing about the session follows from that - the callback of the editor
	 * server is still the only word on whether the document was written - so the report changes no state
	 * and is not shown to the user; it is there to tell a silent session apart from a broken editor
	 * afterwards.
	 */
	public function reportEditorFailureAction(
		Models\DocumentSession $session,
		string $reason,
		?int $editorCode = null,
		?string $editorMessage = null,
	): ?array
	{
		if (!in_array($reason, self::EDITOR_FAILURE_REASONS, true))
		{
			$this->addError(new Error('Unknown reason of the editor failure.', self::ERROR_INVALID_REASON));

			return null;
		}

		// The key of the document is a secret of the session and never reaches the log.
		$this->getSaveLogger()->warning('OnlyOffice editor failure reported by the page: {reason}.', [
			'sessionId' => (int)$session->getId(),
			'objectId' => $session->getObjectId(),
			'userId' => (int)$this->getCurrentUser()?->getId(),
			'reason' => $reason,
			'editorCode' => $editorCode,
			'editorMessage' => $this->cutEditorMessage($editorMessage),
		]);

		return null;
	}

	/**
	 * The text comes from the editor and is only evidence: a long one is cut instead of being refused,
	 * because the record is worth more than its tail.
	 */
	private function cutEditorMessage(?string $editorMessage): ?string
	{
		if ($editorMessage === null)
		{
			return null;
		}

		return mb_substr($editorMessage, 0, self::EDITOR_MESSAGE_LIMIT);
	}

	private function getSaveLogger(): LoggerInterface
	{
		return ServiceLocator::getInstance()->get(DocumentSaveService::LOGGER_SERVICE_ID);
	}

	public function endSessionAction(Models\DocumentSession $session): array
	{
		if ($session->isEdit())
		{
			$countActiveSessions = $session->countActiveSessions();
			$documentInfo = $session->getInfo();
			if ($countActiveSessions <= 1 && $session->isActive())
			{
				if ($documentInfo)
				{
					$documentInfo->setUserCount(0);
				}
			}

			$object = $session->getObject();

			return [
				'mode' => 'edit',
				'file' => [
					'id' => $object?->getId(),
					'name' => $object?->getName(),
				],
				'documentSessionInfo' => [
					'contentStatus' => $documentInfo? $documentInfo->getContentStatus() : null,
					'isFinished' => $documentInfo && $documentInfo->isFinished(),
				],
				'activeSessions' => $countActiveSessions,
			];
		}

		return [
			'mode' => 'view',
		];
	}


	public function downloadAction(Models\DocumentSession $sessionToDownload): ?Response\BFile
	{
		$this->enableExtendedErrorInfo();

		$bfileId = null;
		$fileName = null;
		if ($sessionToDownload->isVersion() && $sessionToDownload->getVersion())
		{
			$bfileId = $sessionToDownload->getVersion()->getFileId();
			$fileName = $sessionToDownload->getVersion()->getName();
		}
		elseif (!$sessionToDownload->isVersion() && $sessionToDownload->getFile())
		{
			$bfileId = $sessionToDownload->getFile()->getFileId();
			$fileName = $sessionToDownload->getFile()->getName();
		}

		if (!$bfileId || !$fileName)
		{
			$this->addError(new Error('Could find file or version for this document session'));

			return null;
		}

		return Response\BFile::createByFileId($bfileId, $fileName);
	}

	public function handleOnlyOfficeAction(Models\DocumentSession $documentSession, JsonPayload $payload): ?Response\Json
	{
		$processingStartedAt = microtime(true);
		$this->enableExtendedErrorInfo();

		$payloadData = $payload->getData();
		$status = $payloadData['status'];
		$signedCallbackFields = $this->signedCallbackFields;
		$this->signedCallbackFields = null;

		$this->processRestrictionLogs($status, $payloadData);

		$userDocumentSessions = [];

		$userIdsForSessions = array_map(
			callback: fn(array $action) => (int)($action['userid'] ?? null),
			array: $payloadData['actions'] ?? [],
		);

		if (!empty($userIdsForSessions))
		{
			$userDocumentSessions = $this->getDocumentSessionsByKeyForUsers(
				documentSessionHash: $documentSession->getExternalHash(),
				userIds: $userIdsForSessions,
			);
		}

		$this->logUsageMetrics($documentSession, $payloadData, $userDocumentSessions);

		$reportBuilder = new SessionReportBuilder();
		$channelReport = null;
		$channelCommand = SessionReportBuilder::COMMAND_SESSION_END;

		switch ($status)
		{
			case self::STATUS_IS_BEING_EDITED:
				$this->handleDocumentIsEditing($documentSession, $payloadData, $userDocumentSessions);
				break;

			case self::STATUS_IS_READY_FOR_SAVE:
			case self::STATUS_ERROR_WHILE_SAVING:
				$this->terminateSessionsOfEditorsWithoutTheRight($documentSession, $payloadData);
				$this->sendDocumentClosedWithChangesAnalytics($documentSession);
				$documentInfo = $documentSession->getInfo();
				$saveResult = $this->saveFinalDocument(
					$documentSession,
					$payloadData,
					$processingStartedAt,
					$documentInfo,
					$signedCallbackFields,
				);
				$channelReport = $reportBuilder->buildSessionEndReport(
					$documentSession,
					$documentInfo,
					$saveResult->isSuccess(),
					$this->readFailureCategory($saveResult),
				);
				break;

			case self::STATUS_CLOSE_WITHOUT_CHANGES:
				$this->handleDocumentClosedWithoutChanges($documentSession);
				$channelReport = $reportBuilder->buildSessionEndReport(
					$documentSession,
					$documentSession->getInfo(),
					wasDocumentWritten: false,
				);
				break;

			case self::STATUS_FORCE_SAVE:
			case self::STATUS_ERROR_WHILE_FORCE_SAVING:
				$this->terminateSessionsOfEditorsWithoutTheRight($documentSession, $payloadData);
				// No mark of a save in progress here: an intermediate save is written while the people are
				// still in the document, and a key with users in it never looks abandoned to a second opening.
				$documentInfo = $documentSession->getInfo();
				$saveResult = $this->saveDocument(
					$documentSession,
					$payloadData,
					$processingStartedAt,
					signedCallbackFields: $signedCallbackFields,
				);
				$this->markIntermediateSave($documentInfo, $saveResult->isSuccess());
				$channelReport = $reportBuilder->buildIntermediateSaveReport(
					$documentSession,
					$documentInfo,
					$saveResult->isSuccess(),
					$this->readFailureCategory($saveResult),
				);
				$channelCommand = SessionReportBuilder::COMMAND_INTERMEDIATE_SAVE;
				break;
		}

		if ($channelReport !== null)
		{
			$this->sendEventToDocumentChannel($documentSession, $channelCommand, $channelReport);
		}

		$isFinalCallback = in_array(
			(int)$status,
			[self::STATUS_IS_READY_FOR_SAVE, self::STATUS_ERROR_WHILE_SAVING, self::STATUS_CLOSE_WITHOUT_CHANGES],
			true,
		);
		if ($isFinalCallback && !$this->asksForTheSaveAgain())
		{
			$this->removeTerminatedSessionsOfTheKey($documentSession);
		}

		return $this->makeCallbackResponse();
	}

	/**
	 * The editor server closed the key: its terminated sessions, kept for this callback, are not needed any more,
	 * see {@see TerminatedSessionCleaner}. The check of the rights reaches into the storage and the connectors of
	 * other modules; whatever it throws, the callback is answered as it would be without it.
	 */
	private function removeTerminatedSessionsOfTheKey(Models\DocumentSession $documentSession): void
	{
		try
		{
			(new TerminatedSessionCleaner(ServiceLocator::getInstance()->get(RevokedOnKeyCheck::class)))
				->removeAfterFinalCallback($documentSession->getExternalHash())
			;
		}
		catch (\Throwable $exception)
		{
			// The key of the document is a secret of the session and never reaches the log.
			$this->getSaveLogger()->error(
				'Could not remove the terminated sessions of the key of the session {sessionId}: {message}',
				[
					'sessionId' => (int)$documentSession->getId(),
					'objectId' => $documentSession->getObjectId(),
					'message' => $exception->getMessage(),
				],
			);
		}
	}

	/**
	 * The answer the document server reads to learn whether it has to hand the document over again.
	 * A save that stored nothing is answered with a non-zero code, so the editor keeps the document
	 * instead of considering it saved and dropping it, and hands it over once more.
	 *
	 * That answer is worth giving only while a later attempt could end differently. A version the
	 * write node refused by the content itself would be refused identically every time, and the
	 * protocol of the callback has no third word for it: the document server hands the document
	 * over for every answer but the zero. So the request is closed with the zero, and the refusal
	 * is kept where the refusal belongs - the state of the content is an error, the session gains no
	 * finally saved mark, the participants get no `saved` event and no comment is written for a
	 * version that does not exist.
	 *
	 * The same shape as {@see \Bitrix\Disk\Document\Vibeoffice\Webhook\WebhookProcessor::answerRefusedWrite()},
	 * where a delivery of a refused write is acknowledged and recorded as refused all the same.
	 */
	private function makeCallbackResponse(): Response\Json
	{
		return new Response\Json([
			'error' => $this->asksForTheSaveAgain() ? self::CALLBACK_ERROR_SAVE_FAILED : self::CALLBACK_ERROR_NONE,
		]);
	}

	private function asksForTheSaveAgain(): bool
	{
		return $this->saveFailed && !$this->retryIsPointless;
	}

	/**
	 * Remembers a refusal a second attempt at the same bytes could not get past. The verdict is not
	 * spelled out here: {@see WriteErrorTransportMap} owns the answer to "would the very same
	 * content be refused again", and a code it says nothing about leaves the save retryable.
	 */
	private function rememberRefusalOfTheWriteNode(Disk\File $file): void
	{
		if (WriteErrorTransportMap::findFinalRefusalCode($file->getErrors()) !== null)
		{
			$this->retryIsPointless = true;
		}
	}

	protected function processRestrictionLogs(int $status, array $hookData): void
	{
		$restrictionManager = new Document\OnlyOffice\RestrictionManager();
		if ($restrictionManager->shouldUseRestriction())
		{
			$restrictionManager->processHookData($status, $hookData);
		}
	}

	/**
	 * The state of the content of an intermediate save, which the editing goes on after. The code the
	 * editor server sent says nothing here: only the version written on Disk does.
	 */
	private function markIntermediateSave(?Models\DocumentInfo $documentInfo, bool $wasWritten): void
	{
		if (!$documentInfo)
		{
			return;
		}

		if ($wasWritten)
		{
			$documentInfo->markAsForceSaved();
		}
		else
		{
			$documentInfo->markAsForceSavedWithError();
		}
	}

	private function readFailureCategory(Result $saveResult): ?SaveFailureCategory
	{
		$failureCategory = $saveResult->getData()[DocumentSaveService::DATA_FAILURE_CATEGORY] ?? null;

		return $failureCategory instanceof SaveFailureCategory ? $failureCategory : null;
	}

	protected function handleDocumentClosedWithoutChanges(Models\DocumentSession $documentSession): void
	{
		AddEventToStatFile(
			'disk',
			'disk_oo_doc_closed',
			$documentSession->getExternalHash(),
			ServiceLocator::getInstance()->get('disk.onlyofficeConfiguration')->getServer(),
			'without_changes',
			0
		);

		$this->sendSessionEndAnalyticsEvent($documentSession);

		$this->deactivateDocumentSessions($documentSession->getExternalHash());
		$documentInfo = $documentSession->getInfo();
		if (!$documentInfo)
		{
			return;
		}

		// Read before the state of the content is written over: an intermediate save left a version
		// which the attached objects have not been told about yet.
		if ($documentInfo->wasForceSaved())
		{
			$this->commentAttachedObjectsOnBackground($documentSession);
		}

		$documentInfo->markAsNoChanges();
	}

	protected function handleDocumentIsEditing(
		Models\DocumentSession $documentSession,
		array $payloadData,
		array $userDocumentSessions,
	): void
	{
		if ($payloadData['status'] !== self::STATUS_IS_BEING_EDITED)
		{
			return;
		}

		$onlineUsers = $payloadData['users'] ?? [];
		$onlineUsers = array_map('intval', $onlineUsers);

		$actions = $payloadData['actions'] ?? [];

		$documentInfo = $documentSession->getInfo();
		if ($documentInfo)
		{
			// Read before the state is written over: it is the only trace of a document the editor server kept.
			$wasDocumentKept = $documentInfo->keepsOnlyOfficeEditorContent();

			$documentInfo->markAsEditing();
			$documentInfo->setUserCount(count($onlineUsers));

			if ($wasDocumentKept && $this->hasConnectedUser($actions))
			{
				ServiceLocator::getInstance()->get(KeptDocumentRecovery::class)->scheduleRecovery($documentSession);
			}
		}

		$revokedOnKeyCheck = ServiceLocator::getInstance()->get(RevokedOnKeyCheck::class);
		// The owner and the editors of a file in the trash can keep their rights on it: a person coming back to its
		// key is judged by the deletion, not by the rights. The final save after the drop is written as before.
		$isInTrash = $this->isInTrash($documentSession->getFile());
		$connectedUsers = [];
		$usersToDropFromTrash = [];
		$hasReturnWithoutRight = false;
		foreach ($actions as $action)
		{
			$type = $action['type'] ?? null;
			$userId = (int)($action['userid'] ?? null);
			$userSession = $userDocumentSessions[$userId] ?? null;

			// A person is judged once a callback, whatever number of connects of his it brings.
			if ($type === self::ACTION_TYPE_CONNECT)
			{
				if (isset($connectedUsers[$userId]))
				{
					continue;
				}
				$connectedUsers[$userId] = true;
			}

			// The rights are asked only on a connect: of a person with an ended session on the key, and of one
			// whose inactive session becomes active again below. The former may have no other session on the
			// key, so he is judged before the one he is bound to. On a file in the trash a connect of an editor is a
			// return without the right, while a viewer keeps the view; an inactive session the termination of the
			// trash left alone is ended below, with the rest of the document.
			$isRevoked =
				$type === self::ACTION_TYPE_CONNECT
				&& (
					($isInTrash && !$userSession?->isNonActive() && !$this->isOnlyViewerOnKey($userId))
					|| $revokedOnKeyCheck->isRevokedAmong(
						$this->terminatedSessionsByUser[$userId] ?? [],
						$this->liveSessionsByUser[$userId] ?? [],
					)
				)
			;

			if ($isRevoked)
			{
				// A person whose editing was taken away came back with an old config of the editor. The people
				// of a file in the trash go with one drop of the key.
				if ($isInTrash)
				{
					$usersToDropFromTrash[$userId] = $userId;
				}
				else
				{
					$this->dropUsersFromDocument($documentSession, [$userId]);
				}

				continue;
			}

			if (!$userSession)
			{
				continue;
			}

			if ($type === self::ACTION_TYPE_DISCONNECT)
			{
				if (!in_array($userId, $onlineUsers, true))
				{
					$userSession->setAsNonActive();
				}
			}
			elseif (($type === self::STATUS_IS_BEING_EDITED) && $userSession->isNonActive())
			{
				// A revoke finds no active session of a person who has left the editor and ends nothing of his.
				// Coming back without the right - by every session of his on the key - he is ended the way a
				// revoke ends him: by the termination of the sessions of the document, once a callback. The right
				// is asked before the session is active again, so that a check which fails leaves it inactive.
				$isReturnWithoutRight = ($isInTrash && $userSession->isEdit()) || $revokedOnKeyCheck->isRevoked(
					$this->liveSessionsByUser[$userId] ?? [$userSession],
				);
				$userSession->setAsActive();
				if ($isReturnWithoutRight && !$hasReturnWithoutRight)
				{
					$hasReturnWithoutRight = true;
					if ($isInTrash)
					{
						$this->terminateAllSessionsOfTheDocument($documentSession);
					}
					else
					{
						$this->terminateSessionsOfTheDocument($documentSession);
					}
				}
			}
		}

		if ($usersToDropFromTrash !== [])
		{
			$this->dropUsersFromDocument($documentSession, array_values($usersToDropFromTrash));
		}
	}

	/**
	 * A save of a key with an editor whose session is open while he has lost the right: the pass of the revoke has
	 * not reached the document yet - the rest of a large subtree waits for an agent. The edits of a save cannot be
	 * told apart by the time they were made, so the save is written, as the final save after a drop is, and the
	 * sessions of the document are ended right after the response, apart from the queue of the revoke: the editor
	 * takes no more edits (Bitrix24 task 794050). A save of a key already ended is the one the drop left.
	 *
	 * The check reaches into the rights of the storage and the connectors of other modules. Whatever it throws, the
	 * save is still written: a failed callback is handed over again, and a failure that repeats would cost the edits.
	 */
	private function terminateSessionsOfEditorsWithoutTheRight(
		Models\DocumentSession $documentSession,
		array $payloadData,
	): void
	{
		if ($documentSession->isTerminal())
		{
			return;
		}

		$userIds = array_values(array_unique(array_filter(array_map('intval', (array)($payloadData['users'] ?? [])))));
		try
		{
			$hasEditorWithoutTheRight = ServiceLocator::getInstance()
				->get(RevokedOnKeyCheck::class)
				->hasLiveEditorWithoutTheRight($documentSession->getExternalHash(), $userIds)
			;
			if ($hasEditorWithoutTheRight)
			{
				$this->terminateSessionsOfTheDocument($documentSession);
			}
		}
		catch (\Throwable $exception)
		{
			// The key of the document is a secret of the session and never reaches the log.
			$this->getSaveLogger()->error(
				'Could not check the rights of the editors of the session {sessionId} before its save: {message}',
				[
					'sessionId' => (int)$documentSession->getId(),
					'objectId' => $documentSession->getObjectId(),
					'message' => $exception->getMessage(),
				],
			);
		}
	}

	/**
	 * The sessions of the document are gone over after the response, as after a revoke, once a callback: the first
	 * drop of an editor keeps the final save of the key, and a drop the server does not take is repeated.
	 */
	private function terminateSessionsOfTheDocument(Models\DocumentSession $documentSession): void
	{
		$file = $documentSession->getFile();
		if ($file instanceof Disk\BaseObject)
		{
			ServiceLocator::getInstance()->get(RightsRevokeSessionTerminator::class)->scheduleFor(
				$file,
				(int)$documentSession->getUserId(),
			);
		}
	}

	/**
	 * The editing sessions of a file in the trash are ended whatever the rights are, after the response, once a
	 * callback, by the terminator of the trash: the rights of the owner and of the editors survive the deletion, so
	 * the termination of a revoke would end none of them. The views are left alone: the viewing of a file in the
	 * trash is allowed. Whether the file is still in the trash is asked when it runs.
	 */
	private function terminateAllSessionsOfTheDocument(Models\DocumentSession $documentSession): void
	{
		$realObject = $documentSession->getFile()?->getRealObject();
		if ($realObject instanceof Disk\File)
		{
			ServiceLocator::getInstance()->get(TrashSessionTerminator::class)->scheduleEditingFor(
				$realObject,
				(int)$documentSession->getUserId(),
			);
		}
	}

	/**
	 * Whether all the rows of the person on the key of the callback are viewing ones. A person with no row at all is
	 * not a viewer: nothing lets him into the key.
	 */
	private function isOnlyViewerOnKey(int $userId): bool
	{
		$sessions = array_merge(
			$this->terminatedSessionsByUser[$userId] ?? [],
			$this->liveSessionsByUser[$userId] ?? [],
		);
		foreach ($sessions as $session)
		{
			if ($session->isEdit())
			{
				return false;
			}
		}

		return $sessions !== [];
	}

	private function hasConnectedUser(array $actions): bool
	{
		foreach ($actions as $action)
		{
			if ((int)($action['type'] ?? -1) === self::ACTION_TYPE_CONNECT)
			{
				return true;
			}
		}

		return false;
	}

	protected function getDocumentSessionsByKeyForUsers(string $documentSessionHash, array $userIds): array
	{
		$sessions = DocumentSession::getModelList([
			'filter' => [
				'=EXTERNAL_HASH' => $documentSessionHash,
				'@USER_ID' => $userIds,
			]
		]);

		$byUser = [];
		$this->terminatedSessionsByUser = [];
		$this->liveSessionsByUser = [];
		foreach ($sessions as $session)
		{
			$userId = $session->getUserId();
			if ($session->isTerminal())
			{
				$this->terminatedSessionsByUser[$userId][] = $session;

				continue;
			}

			$this->liveSessionsByUser[$userId][] = $session;
			$byUser[$userId] = $session;
		}

		return $byUser;
	}

	/**
	 * @param int[] $userIds
	 */
	private function dropUsersFromDocument(DocumentSession $documentSession, array $userIds): void
	{
		try
		{
			CommandServiceClientFactory::createCommandServiceClient()->drop(
				$documentSession->getExternalHash(),
				array_map('strval', $userIds),
			);
		}
		catch (\Throwable $exception)
		{
			// The key of the document is a secret of the session and never reaches the log.
			$this->getSaveLogger()->error(
				'Could not drop the users {userId} from the document of the session {sessionId}: {message}',
				[
					'userId' => implode(', ', $userIds),
					'sessionId' => (int)$documentSession->getId(),
					'objectId' => $documentSession->getObjectId(),
					'message' => $exception->getMessage(),
				],
			);
		}
	}

	/**
	 * @param string $documentSessionHash
	 * @return DocumentSession[]
	 */
	protected function getDocumentSessionsByKey(string $documentSessionHash): array
	{
		if ($this->documentSessions === null)
		{
			$this->documentSessions = DocumentSession::getModelList([
				'filter' => [
					'=EXTERNAL_HASH' => $documentSessionHash,
					'!@STATUS' => Models\DocumentSessionTable::TERMINAL_STATUSES,
				]
			]);
		}

		return $this->documentSessions;
	}

	protected function commentAttachedObjectsOnBackground(Models\DocumentSession $documentSession): void
	{
		Application::getInstance()->addBackgroundJob(function () use ($documentSession){
			$this->commentAttachedObjects($documentSession);
		});
	}

	protected function commentAttachedObjects(DocumentSession $documentSession): void
	{
		$file = $documentSession->getFile();
		if (!$file)
		{
			return;
		}

		$lastVersion = $file->getLastVersion();
		if (!$lastVersion)
		{
			return;
		}

		$file->commentAttachedObjects($lastVersion);
	}

	protected function deactivateDocumentSessions(string $documentSessionHash): void
	{
		Models\DocumentSessionTable::deactivateByHash($documentSessionHash);
	}

	/**
	 * The final save of the session, with the key marked as being saved while it goes on.
	 *
	 * Without the mark a save slower than the two minutes of inactivity looks abandoned to a second
	 * opening, which then edits the stale document under a new key and overwrites the version this very
	 * webhook is writing. The mark is set again right before the version is written - the writing of a
	 * document of up to a hundred megabytes into a cloud storage is bounded by nothing - and released
	 * after the state of the content is written, so nothing between the two sees a key which is neither
	 * saving nor finished.
	 */
	private function saveFinalDocument(
		DocumentSession $documentSession,
		array $payloadData,
		float $processingStartedAt,
		?Models\DocumentInfo $documentInfo,
		?array $signedCallbackFields,
	): Result
	{
		$this->warnAboutFinalCallbackOfFinishedKey($documentSession, $documentInfo);

		$savingMarker = ServiceLocator::getInstance()->get(SavingMarker::class);
		$externalHash = $documentSession->getExternalHash();
		$wasMarkedAsSaving = $savingMarker->trySet($externalHash);

		$renewMarkBeforeWrite =
			$wasMarkedAsSaving
				? static fn(): bool => $savingMarker->trySet($externalHash)
				: null
		;

		try
		{
			$saveResult = $this->saveDocument(
				$documentSession,
				$payloadData,
				$processingStartedAt,
				$renewMarkBeforeWrite,
				$signedCallbackFields,
			);
			if ($saveResult->isSuccess())
			{
				$documentInfo?->markAsSaved();
				$this->deactivateDocumentSessions($externalHash);
				$this->commentAttachedObjectsOnBackground($documentSession);
			}
			elseif ($this->retryIsPointless)
			{
				// The request is closed with the zero, and the editor server drops the document it held:
				// no kept key is left to come back to, and the next opening starts from the copy on Disk.
				$documentInfo?->markAsSavedWithError();
			}
			else
			{
				// The sessions of the key stay active and the key stays the same: the editor server keeps
				// the document of a rejected save, and the next opening has to find that same document.
				$documentInfo?->markAsSaveRejected();
			}

			return $saveResult;
		}
		finally
		{
			if ($wasMarkedAsSaving)
			{
				$savingMarker->tryDelete($externalHash);
			}
		}
	}

	/**
	 * The document is written all the same. The value goes into the text, because the event log behind
	 * this channel keeps nothing of the context but the id of the object.
	 */
	private function warnAboutFinalCallbackOfFinishedKey(
		DocumentSession $documentSession,
		?Models\DocumentInfo $documentInfo,
	): void
	{
		if (!$documentInfo?->wasFinallySaved() || $documentSession->countActiveSessions() !== 0)
		{
			return;
		}

		$lastVersionTime = $documentSession->getFile()?->getLastVersion()?->getCreateTime();

		$this->getSaveLogger()->warning(
			'OnlyOffice final callback for a finished key, newer version: {hasNewerVersion}.',
			[
				'sessionId' => (int)$documentSession->getId(),
				'objectId' => (int)$documentSession->getObjectId(),
				'hasNewerVersion' => $lastVersionTime !== null
					&& $lastVersionTime->getTimestamp() > $documentInfo->getUpdateTime()->getTimestamp(),
			],
		);
	}

	/**
	 * The outcome of the writing of the version on Disk.
	 *
	 * The limit of execution is raised before the download: the default one of the portal can be shorter
	 * than the budget of the download plus the writing, and then the webhook dies without an answer. It
	 * bounds the processor time of the webhook and nothing by the clock, which is why the lifetime of
	 * the mark of a save in progress is not derived from it. An intermediate save is raised just as far:
	 * it downloads and writes the same document, and a limit cut for it would kill the webhook of a large
	 * document exactly where the answer matters.
	 *
	 * @param \Closure|null $beforeWrite called between the downloading and the writing of the version.
	 */
	private function saveDocument(
		DocumentSession $documentSession,
		array $payloadData,
		float $processingStartedAt,
		?\Closure $beforeWrite = null,
		?array $signedCallbackFields = null,
	): Result
	{
		$serviceLocator = ServiceLocator::getInstance();
		set_time_limit($serviceLocator->get(SaveTimingConfig::class)->executionLimit);

		$saveResult = $serviceLocator
			->get(DocumentSaveService::class)
			->save(
				$documentSession,
				$payloadData,
				$processingStartedAt,
				$beforeWrite,
				$this->buildEditingSessionWriteOptions($documentSession),
				$signedCallbackFields,
			)
		;

		if ($saveResult->isSuccess())
		{
			$this->sendEventToParticipants($documentSession->getExternalHash(), 'saved');
		}
		else
		{
			$this->saveFailed = true;
			$object = $documentSession->getObject();
			if ($object)
			{
				$this->rememberRefusalOfTheWriteNode($object);
			}
		}

		return $saveResult;
	}

	/**
	 * Context of a write coming out of an editing session, with the time that session began: the
	 * write node is told both what it is and when it started, and it is that mark which keeps the
	 * quota and the policy of formats from taking the work of the user away mid-session. The version is
	 * judged by the policy of the participant who opened the session, not of the author of the last edit.
	 */
	private function buildEditingSessionWriteOptions(DocumentSession $documentSession): array
	{
		return [
			'commentAttachedObjects' => false,
			WriteOperationContext::OPTION_KEY => WriteOperationContext::EditingSession,
			WriteOperationContext::OPTION_KEY_EDITING_SESSION_STARTED_AT => $documentSession->getCreateTime()->getTimestamp(),
			WriteOperationContext::OPTION_KEY_EDITING_SESSION_OWNER_ID => $documentSession->getUserId(),
		];
	}

	private function sendDocumentClosedWithChangesAnalytics(DocumentSession $documentSession): void
	{
		AddEventToStatFile(
			'disk',
			'disk_oo_doc_closed',
			$documentSession->getExternalHash(),
			ServiceLocator::getInstance()->get('disk.onlyofficeConfiguration')->getServer(),
			'with_changes',
			0
		);

		$this->sendSessionEndAnalyticsEvent($documentSession);
	}

	/**
	 * The agent of interrupted sessions reports to the same channel, so the delivery and its answer to a
	 * document which is already gone live in {@see DocumentChannelReporter}.
	 */
	protected function sendEventToDocumentChannel(
		Models\DocumentSession $documentSession,
		string $command,
		array $report,
	): void
	{
		ServiceLocator::getInstance()
			->get(DocumentChannelReporter::class)
			->send($documentSession, $command, $report)
		;
	}

	protected function sendEventToParticipants(string $documentSessionHash, string $event): void
	{
		foreach ($this->getDocumentSessionsByKey($documentSessionHash) as $session)
		{
			Driver::getInstance()->sendEvent($session->getUserId(), 'onlyoffice', [
				'object' => [
					'id' => $session->getObjectId(),
				],
				'documentSession' => [
					'hash' => $documentSessionHash,
				],
				'event' => $event,
			]);
		}
	}

	private function logUsageMetrics(
		Models\DocumentSession $documentSession,
		array $payloadData,
		array $userDocumentSessions,
	): void
	{
		$server = ServiceLocator::getInstance()->get('disk.onlyofficeConfiguration')->getServer();
		$actions = $payloadData['actions'] ?? [];
		foreach ($actions as $action)
		{
			$type = $action['type'] ?? null;
			$userId = (int)($action['userid'] ?? null);
			$userDocumentSession = $userDocumentSessions[$userId] ?? null;

			if ($type === self::ACTION_TYPE_DISCONNECT)
			{
				AddEventToStatFile('disk', 'disk_oo_user_disconnect', $documentSession->getExternalHash(), $server, '', $userId);

				if ($userDocumentSession instanceof DocumentSession)
				{
					$this->sendUserSessionEndAnalyticsEvent($userDocumentSession, $userId);
				}
			}
			elseif ($type === self::STATUS_IS_BEING_EDITED)
			{
				AddEventToStatFile('disk', 'disk_oo_user_join', $documentSession->getExternalHash(), $server, '', $userId);

				if ($userDocumentSession instanceof DocumentSession)
				{
					$this->sendUserSessionStartAnalyticsEvent($userDocumentSession, $userId);
				}
			}
		}
	}

	public function createDocumentAction(
		string $typeFile,
		?\Bitrix\Disk\Folder $targetFolder = null,
		array $analytics = [],
	): ?array
	{
		Document\Vibeoffice\Box\AutoConnectAgent::scheduleOnDocumentOpen();

		$uls = $this->unifiedLinkUrl->getUlsFromRequest($this->request);
		$newFile = $this->createDocument($typeFile, $targetFolder, $analytics, $uls);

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
		?\Bitrix\Disk\Folder $targetFolder = null,
		array $analytics = [],
	): ?HttpResponse
	{
		$uls = $this->unifiedLinkUrl->getUlsFromRequest($this->request);
		$newFile = $this->createDocument($typeFile, $targetFolder, $analytics, $uls);

		if (!$newFile)
		{
			return null;
		}

		return $this->loadDocumentEditorAction($newFile);
	}

	private function createDocument(
		string $typeFile,
		?\Bitrix\Disk\Folder $targetFolder = null,
		array $analytics = [],
		?string $uls = null,
	): ?Disk\File
	{
		$createBlankDocumentScenario = new Document\OnlyOffice\CreateBlankDocumentScenario(
			(int)($this->getCurrentUser()?->getId() ?? 0),
			Context::getCurrent()?->getLanguage(),
		);

		if ($targetFolder)
		{
			$shouldCheckUnifiedLink =
				is_string($uls)
				&& $this->unifiedLinkAccessService->validateUlsForObjectId(
					objectId: $targetFolder->getId(),
					uls: $uls,
				)
			;

			$result = $createBlankDocumentScenario->createBlank(
				typeFile: $typeFile,
				targetFolder: $targetFolder,
				analytics: $analytics,
				shouldCheckUnifiedLink: $shouldCheckUnifiedLink,
			);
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

	public function loadDocumentEditorByViewSessionAction(Models\DocumentSession $documentSession): ?HttpResponse
	{
		Document\Vibeoffice\Box\AutoConnectAgent::scheduleOnDocumentOpen();

		if ($documentSession->isTerminal())
		{
			$this->addError(new Error("Session {$documentSession->getId()} is terminated."));

			return null;
		}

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

		// The owner of a file in the trash can keeps the right to edit it.
		if ($this->isInTrash($documentSession->getFile()))
		{
			return $this->showNotFoundPageAction();
		}

		$file = $documentSession->getFile();
		if ($file && Driver::getInstance()->getDocumentHandlersManager()->shouldOpenOnlyOfficeFileInVibeoffice($file))
		{
			$context = $documentSession->getContextRaw() !== null ? $documentSession->getContext() : null;
			if (
				$context?->getExternalLinkId() !== null
				|| $documentSession->getExternalLinkId() !== null
				|| ($context?->getAttachedObjectId() !== null && $context->getAttachedObject() === null)
				|| ($documentSession->isVersion() && $documentSession->getVersion() === null)
			)
			{
				return $this->showNotFoundPageAction();
			}

			$action = $documentSession->isVersion() ? 'loadDocumentViewer' : 'loadDocumentEditor';
			$url = UrlManager::getInstance()->create('disk.api.vibeoffice.' . $action, [
				'objectId' => $file->getId(),
				'versionId' => $documentSession->getVersionId(),
				'attachedObjectId' => $context?->getAttachedObjectId(),
				'requireAttachment' => $context?->getAttachedObjectId() !== null,
			]);

			return $this->redirectTo($url);
		}

		if (!OnlyOfficeHandler::isEnabled())
		{
			return $this->showNotFoundPageAction();
		}

		$createdSession = $documentSession->createEditSession();
		if (!$createdSession)
		{
			$this->addErrors($documentSession->getErrors());

			return null;
		}

		if ($createdSession->getId() != $documentSession->getId())
		{
			$documentSession->delete();
		}

		$documentSession = $createdSession;

		/** @see \DiskFileEditorOnlyOfficeController::getSliderContentAction */
		$link = UrlManager::getInstance()->create('getSliderContent', [
			'c' => 'bitrix:disk.file.editor-onlyoffice',
			'mode' => Router::COMPONENT_MODE_AJAX,
			'documentSessionId' => $documentSession->getId(),
			'documentSessionHash' => $documentSession->getExternalHash(),
		]);

		return $this->redirectTo($link);
	}

	public function loadDocumentEditorAction(
		Disk\File $object = null,
		Disk\AttachedObject $attachedObject = null,
		int $editorMode = Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL
	): ?HttpResponse
	{
		$canEdit = false;
		if ($attachedObject && !$attachedObject->canUpdate(User::resolveUserId($this->getCurrentUser())))
		{
			$attachedObject = null;
		}
		elseif ($attachedObject)
		{
			$canEdit = true;
		}

		if ($object && $attachedObject && ($object->getId() != $attachedObject->getObjectId()))
		{
			$object = null;
		}

		$uls = $object ? $this->getUnifiedLinkSignatureForFile($object) : null;

		if ($object && !$canEdit)
		{
			$securityContext = $object->getStorage()->getCurrentUserSecurityContext(
				shouldCheckUnifiedLink: is_string($uls),
			);

			if ($object->canUpdate($securityContext))
			{
				$canEdit = true;
			}
		}

		$file = $object ?? $attachedObject?->getFile();
		// The owner and the editors of a file in the trash can keep their rights on it.
		if (!$canEdit || $this->isInTrash($file))
		{
			return $this->showNotFoundPageAction();
		}

		$lock = Disk\Configuration::isEnabledObjectLock() ? $file?->getLock() : null;
		$sessionType = $lock && $lock->isExclusive() && !$lock->canUnlock(User::resolveUserId($this->getCurrentUser()))
			? DocumentSession::TYPE_VIEW
			: DocumentSession::TYPE_EDIT
		;

		return $this->loadDocumentEditor($object, null, $attachedObject, $sessionType, $editorMode, $uls);
	}

	private function getUnifiedLinkSignatureForFile(Disk\File $object): ?string
	{
		$uls = $this->unifiedLinkUrl->getUlsFromRequest($this->request);

		if (!is_string($uls))
		{
			return null;
		}

		if (
			!$this->unifiedLinkAccessService->validateUlsForObjectId(
				objectId: $object->getId(),
				uls: $uls,
			)
		)
		{
			return null;
		}

		return $uls;
	}

	public function loadDocumentViewerAction(
		Disk\File $object = null,
		Disk\Version $version = null,
		Disk\AttachedObject $attachedObject = null,
		int $editorMode = Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL
	): ?HttpResponse
	{
		if ($version === null && (int)$this->getRequest()->get('versionId') > 0)
		{
			return $this->showNotFoundPageAction();
		}

		if ($object && $version && $object->getId() != $version->getObjectId())
		{
			$object = null;
		}

		if ($object === null && $version)
		{
			$object = $version->getObject();
		}

		$canRead = false;
		if ($attachedObject && !$attachedObject->canRead(User::resolveUserId($this->getCurrentUser())))
		{
			$attachedObject = null;
		}
		elseif ($attachedObject && $this->isSelectedContentCoveredByAttachedObject($attachedObject, $version))
		{
			$canRead = true;
		}

		if ($object && $attachedObject && ($object->getId() != $attachedObject->getObjectId()))
		{
			$object = null;
		}

		if ($object && !$canRead)
		{
			$securityContext = $object->getStorage()->getCurrentUserSecurityContext();
			if ($object->canRead($securityContext))
			{
				$canRead = true;
			}
		}

		if (!$canRead)
		{
			return $this->showNotFoundPageAction();
		}

		return $this->loadDocumentEditor($object, $version, $attachedObject, DocumentSession::TYPE_VIEW, $editorMode);
	}

	/**
	 * The right to read an attachment reaches only the content the attachment holds, not any version passed with it.
	 */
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

	protected function loadDocumentEditor(
		?Disk\File $object,
		?Disk\Version $version,
		?Disk\AttachedObject $attachedObject,
		int $type,
		int $editorMode = Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL,
		?string $uls = null,
	): ?HttpResponse
	{
		Document\Vibeoffice\Box\AutoConnectAgent::scheduleOnDocumentOpen();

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
		if (!($file instanceof \Bitrix\Disk\File))
		{
			$this->addError(new Error('Could not find the file (content).'));

			return null;
		}

		$driver = Driver::getInstance();
		if ($driver->getDocumentHandlersManager()->shouldOpenOnlyOfficeFileInVibeoffice($file))
		{
			$view = $type === DocumentSession::TYPE_VIEW;
			if ($uls !== null)
			{
				$options = [
					'attachedId' => $attachedObject?->getId(),
					'exactMode' => true,
					'additionalQueryParams' => $this->unifiedLinkUrl->addUlsToParams([], $uls),
				];
				$urlManager = $driver->getUrlManager();
				$url = $view
					? $urlManager->getUnifiedLink($file, $options)
					: $urlManager->getUnifiedEditLink($file, $options);

				return $this->redirectTo($url);
			}

			$action = $view ? 'loadDocumentViewer' : 'loadDocumentEditor';
			$url = UrlManager::getInstance()->create('disk.api.vibeoffice.' . $action, [
				'objectId' => $object?->getId(),
				'versionId' => $version?->getId(),
				'attachedObjectId' => $attachedObject?->getId(),
				'editorMode' => $editorMode,
				'requireAttachment' => $attachedObject !== null,
			]);

			return $this->redirectTo($url);
		}

		if (!OnlyOfficeHandler::isEnabled())
		{
			return $this->showNotFoundPageAction();
		}

		$trackedObjectManager = $driver->getTrackedObjectManager();
		if ($attachedObject)
		{
			$trackedObjectManager->pushAttachedObject($this->getCurrentUser()->getId(), $attachedObject, true);
		}
		else
		{
			$trackedObjectManager->pushFile($this->getCurrentUser()->getId(), $file, true);
		}

		$documentSessionContext = Models\DocumentSessionContext::tryBuildByAttachedObject($attachedObject, $file);

		$sessionManager = new Document\OnlyOffice\DocumentSessionManager();
		$sessionManager
			->setUserId($this->getCurrentUser()->getId())
			->setSessionType($type)
			->setSessionContext($documentSessionContext)
			->setFile($object)
			->setVersion($version)
			->setAttachedObject($attachedObject)
		;

		if (!$sessionManager->lock())
		{
			$this->addError(new Error('Could not getting lock for the session.'));

			return null;
		}
		$documentSession = $sessionManager->findOrCreateSession();
		if (!$documentSession)
		{
			$this->addErrors($documentSession->getErrors());

			return null;
		}
		$sessionManager->unlock();

		$sliderContentParams = [
			'c' => 'bitrix:disk.file.editor-onlyoffice',
			'mode' => Router::COMPONENT_MODE_AJAX,
			'documentSessionId' => $documentSession->getId(),
			'documentSessionHash' => $documentSession->getExternalHash(),
			'editorMode' => $editorMode,
		];

		if (is_string($uls))
		{
			$sliderContentParams = $this->unifiedLinkUrl->addUlsToParams($sliderContentParams, $uls);
		}

		/** @see \DiskFileEditorOnlyOfficeController::getSliderContentAction */
		$link = UrlManager::getInstance()->create('getSliderContent', $sliderContentParams);

		return $this->redirectTo($link);
	}

	public function showNotFoundPageAction()
	{
		/** @see \DiskFileEditorOnlyOfficeController::showNotFoundAction() */
		$link = UrlManager::getInstance()->create('showNotFound', [
			'c' => 'bitrix:disk.file.editor-onlyoffice',
			'mode' => Router::COMPONENT_MODE_AJAX,
		]);

		return $this->redirectTo($link);
	}

	private function enableExtendedErrorInfo(): void
	{
		$this->addExtendedErrorInfo = true;
	}

	protected function runProcessingThrowable(\Throwable $throwable)
	{
		parent::runProcessingThrowable($throwable);

		if ($this->addExtendedErrorInfo)
		{
			$httpRequest = Context::getCurrent()->getRequest();
			$this->addError(new Disk\Internals\Error\Error(
				'Detailed info',
				'onlyoffice-01',
				[
					'r' => $httpRequest->getDecodedUri(),
					'h' => $httpRequest->getHttpHost(),
				]
			));
		}
	}

	protected function sendSessionEndAnalyticsEvent(DocumentSession $documentSession): void
	{
		Application::getInstance()->addBackgroundJob(function () use ($documentSession) {
			$analyticsEvent = (new AnalyticsEvent(
				event: 'session_end',
				tool: 'docs',
				category: 'docs',
			))
				->setUserId(0)
				->setP2("sessionHash_{$documentSession->getExternalHash()}")
			;

			$openType = Disk\Analytics\Enum\OpenTypeEnum::getByDocumentSessionType($documentSession->getType());

			if ($openType instanceof Disk\Analytics\Enum\OpenTypeEnum)
			{
				$analyticsEvent->setType($openType->value);
			}

			$domain = ServiceLocator::getInstance()->get('disk.onlyofficeConfiguration')->getDomain();

			if (is_string($domain))
			{
				$analyticsEvent->setSection($domain);
			}

			$file = $documentSession->getFile();

			if ($file instanceof Disk\File)
			{
				$docType = Disk\Analytics\Enum\DocumentTypeEnum::getByExtension($file->getExtension());

				if ($docType instanceof Disk\Analytics\Enum\DocumentTypeEnum)
				{
					$analyticsEvent->setP3($docType->value);
				}

				$analyticsEvent->setP4("fileId_{$file->getId()}");
			}

			$analyticsEvent->send();
		});
	}

	protected function sendUserSessionStartAnalyticsEvent(DocumentSession $documentSession, int $userId): void
	{
		$this->sendUserSessionAnalyticsEvent($documentSession, $userId, true);
	}

	protected function sendUserSessionEndAnalyticsEvent(DocumentSession $documentSession, int $userId): void
	{
		$this->sendUserSessionAnalyticsEvent($documentSession, $userId, false);
	}

	protected function sendUserSessionAnalyticsEvent(
		DocumentSession $documentSession,
		int $userId,
		bool $isStart,
	): void
	{
		Application::getInstance()->addBackgroundJob(function () use ($documentSession, $userId, $isStart) {
			$event = $isStart ? 'user_session_start' : 'user_session_end';

			$analyticsEvent = (new AnalyticsEvent(
				event: $event,
				tool: 'docs',
				category: 'docs',
			))
				->setUserId($userId)
				->setP2("sessionHash_{$documentSession->getExternalHash()}")
				->setP5("sessionId_{$documentSession->getId()}")
			;

			$openType = Disk\Analytics\Enum\OpenTypeEnum::getByDocumentSessionType($documentSession->getType());

			if ($openType instanceof Disk\Analytics\Enum\OpenTypeEnum)
			{
				$analyticsEvent->setType($openType->value);
			}

			$domain = ServiceLocator::getInstance()->get('disk.onlyofficeConfiguration')->getDomain();

			if (is_string($domain))
			{
				$analyticsEvent->setSection($domain);
			}

			$file = $documentSession->getFile();

			if ($file instanceof Disk\File)
			{
				$docType = Disk\Analytics\Enum\DocumentTypeEnum::getByExtension($file->getExtension());

				if ($docType instanceof Disk\Analytics\Enum\DocumentTypeEnum)
				{
					$analyticsEvent->setP3($docType->value);
				}

				$analyticsEvent->setP4("fileId_{$file->getId()}");
			}

			$analyticsEvent->send();
		});
	}
}
