<?php

namespace Bitrix\Sign\Operation;

use Bitrix\Main;
use Bitrix\Sign\Contract\Operation;
use Bitrix\Sign\Debug\Logger;
use Bitrix\Sign\Item\Document;
use Bitrix\Sign\Operation\Result\ConfigureResult;
use Bitrix\Sign\Operation\Result\FillFieldsResult;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Sign\Document\DirectorSigningGuardService;
use Bitrix\Sign\Service\Sign\DocumentAgentService;
use Bitrix\Sign\Service\Sign\PlaceholderBlockService;
use Bitrix\Sign\Service\Sign\Wizard\AcceptedDocumentGuard;
use Bitrix\Sign\Service\Sign\Wizard\DocumentMutationContext;
use Bitrix\Sign\Type\DocumentStatus;

class ConfigureFillAndStart implements Operation
{
	/**
	 * The name the configure activity of the business process takes around its own writes. Both
	 * holders name it the same on purpose: the pair is what excludes them from each other.
	 */
	private const CONFIGURE_LOCK_NAME_PREFIX = 'sign_document_configure_';

	/**
	 * States of the signing service (its vocabulary, not the portal's) in which the service can no
	 * longer be waiting for the portal, so a rejected configuration means the two sides really have
	 * diverged. The assembly states (`new`, `uploading`, `uploaded`) and `ready` are left out: there
	 * the portal running ahead is an ordinary race, and a record about it would be noise.
	 *
	 * Shared with `Operation\HandOut\CreateServiceDocument`, which tells the same two things apart on
	 * the same refusal of the service: two lists would drift on the first state the service adds.
	 */
	public const SERVICE_DIVERGENT_STATUSES = ['sign', 'done', 'stopped'];

	private readonly Document $document;
	private readonly DocumentRepository $documentRepository;
	private readonly PlaceholderBlockService $placeholderBlockService;
	private readonly DirectorSigningGuardService $directorSigningGuardService;
	private readonly DocumentAgentService $documentAgentService;
	private readonly Logger $logger;
	private readonly ?\Closure $profileFieldUpdater;

	public function __construct(
		private readonly string $uid,
		?DocumentRepository $documentRepository = null,
		?PlaceholderBlockService $placeholderBlockService = null,
		?DirectorSigningGuardService $directorSigningGuardService = null,
		?DocumentAgentService $documentAgentService = null,
		?Logger $logger = null,
		private readonly ?DocumentMutationContext $mutationContext = null,
		private readonly ?AcceptedDocumentGuard $acceptedDocumentGuard = null,
		?callable $profileFieldUpdater = null,
	)
	{
		$container = Container::instance();
		$this->logger = $logger ?? $container->getLogger();
		$this->documentRepository = $documentRepository ?? $container->getDocumentRepository();
		$this->placeholderBlockService = $placeholderBlockService ?? $container->getPlaceholderBlockService();
		$this->directorSigningGuardService = $directorSigningGuardService
			?? $container->getDirectorSigningGuardService();
		$this->documentAgentService = $documentAgentService ?? $container->getDocumentAgentService();
		$this->profileFieldUpdater = $profileFieldUpdater === null
			? null
			: \Closure::fromCallable($profileFieldUpdater);
	}

	public function launch(): Main\Result|ConfigureResult
	{
		$document = $this->documentRepository->getByUid($this->uid);
		if ($document === null)
		{
			return $this->documentDoesNotExistError();
		}
		$this->document = $document;

		if ($this->document->isTemplated())
		{
			// Every configuration path of the portal goes through here, and configuring is what creates
			// the members of the document in the signing service. Members on a template would take away
			// the only thing that protects it while its flag is unknown: the cleanup lets a document
			// through when the portal never said whether it is a template and the document has members.
			// No flow configures a template today, so a record here names a caller that should not exist.
			$this->logger->warning(
				'Refused to configure templated document {uid} (template {templateId})',
				[
					'uid' => $this->document->uid,
					'templateId' => $this->document->templateId,
				],
			);

			return (new Main\Result())
				->addError(new Main\Error('Can not configure templated document.'))
			;
		}

		if ($this->document->status === DocumentStatus::SIGNING)
		{
			return new ConfigureResult(true);
		}

		// Also checked in ConfigureDocument; a document already in the READY status skips it entirely.
		$directorSigningResult = $this->directorSigningGuardService->check($this->document);
		if (!$directorSigningResult->isSuccess())
		{
			return $directorSigningResult;
		}

		if ($this->document->status !== DocumentStatus::READY)
		{
			$createBlocksResult = $this->placeholderBlockService->createBlocksForDocument($this->document);

			if (!$createBlocksResult->isSuccess())
			{
				return $createBlocksResult;
			}

			return $this->configure();
		}

		$fillResult = (new \Bitrix\Sign\Operation\SigningService\FillFields(
			$this->document,
			$this->mutationContext,
			$this->acceptedDocumentGuard,
			$this->profileFieldUpdater,
		))->launch();
		if ($fillResult instanceof FillFieldsResult)
		{
			return $this->startOrProgress($fillResult);
		}

		return $fillResult;
	}

	/**
	 * The configure of the document is what takes it out of `uploaded`, and it both reads the status
	 * and writes the next one inside a single call: a writer running beside it reads a status the
	 * call is about to change, and no check of its own can see that. The lock closes exactly that
	 * pair, and it carries the name the configure activity of the business process already takes, so
	 * the two exclude each other instead of each guarding a name of its own.
	 *
	 * A busy document is not an error: the caller is told the work is not finished, and the agent of
	 * repeats comes back to it. That is the same answer a busy signing start gives.
	 *
	 * @see \CBPSignB2EDocumentConfigureActivity::LOCK_NAME_PREFIX the other holder of the name
	 * @see \Bitrix\Sign\Service\Sign\DocumentAgentService::configureAndStart() comes back for it
	 */
	private function configure(): Main\Result|ConfigureResult
	{
		if (!$this->getConfigureLock())
		{
			return new ConfigureResult(false);
		}

		try
		{
			return $this->configureUnderLock();
		}
		finally
		{
			$this->releaseConfigureLock();
		}
	}

	private function configureUnderLock(): Main\Result|ConfigureResult
	{
		// The status the run came in with is older than the lock: while the placeholder blocks were
		// being assembled, a neighbour pass could have configured the document or even started it.
		$fresh = $this->documentRepository->getByUid($this->uid);

		$answer = $this->answerByFreshStatus($fresh);
		if ($answer !== null)
		{
			return $answer;
		}

		$result = (new ConfigureDocument(
			$this->uid,
			mutationContext: $this->mutationContext,
			acceptedDocumentGuard: $this->acceptedDocumentGuard,
		))->launch();
		if (!$result->isSuccess())
		{
			if ($this->isDocumentNotReady($result))
			{
				return new ConfigureResult(false);
			}

			return $result;
		}

		return new ConfigureResult(false, progressed: true);
	}

	/**
	 * The answer to the status a neighbour pass has already moved the document to; `null` means the
	 * document is still the work of this run and it goes on unchanged. Each of the two answers keeps
	 * the source it has elsewhere in the operation: `signing` is answered the way the operation answers
	 * a document that is in `signing` on the way in, and `ready` the way a configure of this very run
	 * ends, with the fields and the start left to the next pass. The list is an allowlist on purpose: the
	 * callback handler writes the status in the word of the signing service, so a status outside the
	 * dictionary of the portal is never a ground to wait for it.
	 */
	private function answerByFreshStatus(?Document $fresh): Main\Result|ConfigureResult|null
	{
		if ($fresh === null)
		{
			return $this->documentDoesNotExistError();
		}

		if ($fresh->status === DocumentStatus::SIGNING)
		{
			return new ConfigureResult(true);
		}

		if ($fresh->status === DocumentStatus::READY)
		{
			// Configuring is done, and filling the fields with the start of the signing belongs to the
			// next pass: that is what a configure of its own run answers here too.
			return new ConfigureResult(false, progressed: true);
		}

		return null;
	}

	private function documentDoesNotExistError(): Main\Result
	{
		return (new Main\Result())
			->addError(new Main\Error("Document with id `$this->uid` doesnt exist"))
		;
	}

	private function isDocumentNotReady(Main\Result $result): bool
	{
		foreach ($result->getErrors() as $error)
		{
			if ($error->getCode() === 'DOCUMENT_INCORRECT_STATE')
			{
				$this->logStatusMismatch($error, $this->document);

				return true;
			}

			// The blank goes to the signing service in a background agent, so a document of a
			// freshly created batch can still be waiting for its turn. The sending is not broken by
			// it: the configure agent comes back to the document once the blank is there.
			if ($this->isWaitingForBlankUpload($error))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The suppression above covers two different things at once: a race with the background blank
	 * assembly, which is normal and stays silent, and a real divergence between the portal and the
	 * service, which is not and used to be invisible. Only the second one is written down; the
	 * decision of the caller is not affected either way.
	 *
	 * A service that reports nothing is an older one, and silence is what the portal did before it
	 * learned to ask; otherwise every race against such a service would produce a false record.
	 */
	private function logStatusMismatch(Main\Error $error, Document $document): void
	{
		$serviceStatus = $error->getCustomData()['has'] ?? null;
		if (!in_array($serviceStatus, self::SERVICE_DIVERGENT_STATUSES, true))
		{
			return;
		}

		$this->logger->error(
			'Document {uid} state diverged: portal {portalStatus}, signing service {serviceStatus}',
			[
				'uid' => $document->uid,
				'portalStatus' => $document->status,
				'serviceStatus' => $serviceStatus,
			],
		);
	}

	private function isWaitingForBlankUpload(Main\Error $error): bool
	{
		if (
			$error->getCode() !== 'SIGN_DOCUMENT_INCORRECT_STATUS'
			|| ($error->getCustomData()['has'] ?? null) !== DocumentStatus::NEW
		)
		{
			return false;
		}

		// Waiting is justified only while somebody is still sending the blanks of this group. A
		// chain that gave up removes itself, and a document outside a group never had one: the
		// sending there happens inside the request, so `new` means a failure to report. Without
		// this the configure agent would reschedule itself for good on a blank the service refuses.
		return $this->documentAgentService->hasUploadGroupBlanksChain((int)$this->document->groupId);
	}

	private function startOrProgress(FillFieldsResult $fillResult): Main\Result|ConfigureResult
	{
		if (!$fillResult->completed)
		{
			return new ConfigureResult(false);
		}

		if (!$this->getSigningStartLock())
		{
			return new ConfigureResult(false);
		}
		$mutationContext = $this->mutationContext;
		if ($mutationContext !== null && $this->acceptedDocumentGuard !== null)
		{
			$mutationContext = $this->acceptedDocumentGuard->getDocumentMutationContext($mutationContext->documentId);
			if ($mutationContext === null)
			{
				$this->releaseSigningStartLock();

				return (new Main\Result())->addError(new Main\Error('Document mutation context is missing'));
			}
			$transition = $this->acceptedDocumentGuard->transitionDocumentMutationStage(
				$mutationContext,
				DocumentMutationContext::KIND_SIGNING_START,
				DocumentMutationContext::PHASE_EXTERNAL_PENDING,
			);
			if (!$transition->isSuccess())
			{
				$this->releaseSigningStartLock();

				return $transition;
			}
			$mutationContext = $transition->getData()['context'];
		}

		$startResult = (new SigningStart(
			$this->document->uid,
			mutationContext: $mutationContext,
			acceptedDocumentGuard: $this->acceptedDocumentGuard,
		))->launch();
		$this->releaseSigningStartLock();
		if ($startResult->isSuccess())
		{
			return new ConfigureResult(true);
		}

		return $startResult;
	}

	/**
	 * Zero timeout: a document another configure is already running for is left to that one and
	 * picked up on the next pass, instead of holding this request for the whole external exchange.
	 */
	private function getConfigureLock(): bool
	{
		return Main\Application::getConnection()->lock($this->getConfigureLockName(), 0);
	}

	private function releaseConfigureLock(): bool
	{
		return Main\Application::getConnection()->unlock($this->getConfigureLockName());
	}

	private function getConfigureLockName(): string
	{
		return self::CONFIGURE_LOCK_NAME_PREFIX . $this->document->uid;
	}

	private function getSigningStartLock(): bool
	{
		return Main\Application::getConnection()->lock($this->getLockName());
	}

	private function releaseSigningStartLock(): bool
	{
		return Main\Application::getConnection()->unlock($this->getLockName());
	}

	private function getLockName(): string
	{
		return "sign_signing_start_{$this->document->uid}";
	}
}
