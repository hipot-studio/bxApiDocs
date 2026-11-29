<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Service\B2e;

use Bitrix\Main;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Sign\Access\AccessController\AccessControllerFactory;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Integration\Bitrix24\B2eTariff;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\Api\Rest\SignDocument\SignDocumentState;
use Bitrix\Sign\Operation\Document\Template\PrepareMemberListForTemplateSend;
use Bitrix\Sign\Operation\Document\Template\Send;
use Bitrix\Sign\Operation\Rest\ListSendableTemplates;
use Bitrix\Sign\Operation\Rest\PrepareDocumentSendResponse;
use Bitrix\Sign\Operation\Rest\PrepareTemplateSendRequest;
use Bitrix\Sign\Rest\V3\DomainExceptionMapper;
use Bitrix\Sign\Rest\V3\Dto\B2e\SentDocumentDto;
use Bitrix\Sign\Rest\V3\Dto\B2e\TemplateDto;
use Bitrix\Sign\Rest\V3\Exception\ErrorCode;
use Bitrix\Sign\Rest\V3\Exception\SignRestException;
use Bitrix\Sign\Rest\V3\Request\B2e\ListTemplatesRequest;
use Bitrix\Sign\Rest\V3\Request\B2e\SendByTemplateRequest;
use Bitrix\Sign\Result\Operation\Document\Template\PrepareMemberListForTemplateSendResult;
use Bitrix\Sign\Result\Operation\Document\Template\SendResult;
use Bitrix\Sign\Result\Operation\Rest\ListSendableTemplatesResult;
use Bitrix\Sign\Result\Operation\Rest\TemplateSendRequestResult;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Sign\DocumentService;
use Bitrix\Sign\Type\Integration\Rest\RestDocumentStatus;
use Psr\Log\LoggerInterface;

/**
 * The behaviour behind sign.b2e.template.*: the controller admits the call and hands the request over.
 *
 * Known pre-write refusals create no document; compensation after creation is best effort.
 * A post-write exception can leave documents or external effects: 500/503 do not prove absence.
 * answerSentDocument() preserves success when reading back the successful Send fails.
 * Texts of domain errors may name the employee, so only their codes reach the answer.
 */
final class TemplateRestService
{
	private const LICENSE_LIMITATIONS_ERROR_CODE = 'LICENSE_LIMITATIONS';

	/** @var \Closure(): bool */
	private readonly \Closure $isB2eRestrictedInCurrentTariff;
	/** @var \Closure(): Main\Result */
	private readonly \Closure $checkLicense;
	/** @var \Closure(int, int): Contract\Operation */
	private readonly \Closure $createListOperation;
	private readonly DomainExceptionMapper $exceptionMapper;
	/** @var \Closure(Item\Document, string): SentDocumentDto */
	private readonly \Closure $readSentDocument;
	private readonly LoggerInterface $logger;

	/**
	 * @param \Closure(): bool|null $isB2eRestrictedInCurrentTariff the plan of the cloud portal
	 * @param \Closure(): Main\Result|null $checkLicense the license of the self-hosted portal
	 * @param \Closure(int $limit, int $offset): Contract\Operation|null $createListOperation
	 * @param \Closure(int): bool|null $isActiveEmployee an active member of the intranet: the responsible must
	 *     be one, the signer may be an active extranet account instead, see PrepareTemplateSendRequest
	 * @param \Closure(Item\Document $sentDocument, string $language): SentDocumentDto|null $readSentDocument
	 *     the answer of a send read back from the portal
	 */
	public function __construct(
		?\Closure $isB2eRestrictedInCurrentTariff = null,
		?\Closure $checkLicense = null,
		?\Closure $createListOperation = null,
		private readonly ?AccessControllerFactory $accessControllerFactory = null,
		private readonly ?\Closure $isActiveEmployee = null,
		private readonly ?DocumentService $documentService = null,
		?DomainExceptionMapper $exceptionMapper = null,
		?\Closure $readSentDocument = null,
		?LoggerInterface $logger = null,
	)
	{
		$this->isB2eRestrictedInCurrentTariff = $isB2eRestrictedInCurrentTariff
			?? static fn(): bool => B2eTariff::instance()->isB2eRestrictedInCurrentTariff()
		;
		$this->checkLicense = $checkLicense
			?? static fn(): Main\Result => Container::instance()->getB2eTariffRestrictionService()->check()
		;
		$this->createListOperation = $createListOperation
			?? static fn(int $limit, int $offset): Contract\Operation => new ListSendableTemplates($limit, $offset)
		;
		$this->exceptionMapper = $exceptionMapper ?? new DomainExceptionMapper(new TemplateErrorRegistry());
		$this->readSentDocument = $readSentDocument ?? self::readSentDocument(...);
		$this->logger = $logger ?? Container::instance()->getLogger('Rest');
	}

	/**
	 * A page holds at most ListSendableTemplates::MAX_LIMIT templates, and a page number counts pages
	 * of that size. The core structure keeps no page number: it turns the number into an offset by its
	 * own limit, up to a thousand, so the number the request carried is passed here as it came.
	 */
	public function list(ListTemplatesRequest $request, ?int $page = null): ListResponse
	{
		$limit = min(
			$request->pagination?->getLimit() ?? ListSendableTemplates::MAX_LIMIT,
			ListSendableTemplates::MAX_LIMIT,
		);
		$offset = $page === null
			? $request->pagination?->getOffset() ?? 0
			: max($page - 1, 0) * $limit
		;

		$result = ($this->createListOperation)($limit, $offset)->launch();
		if (!$result instanceof ListSendableTemplatesResult)
		{
			// the operation fails only without a current user, and the admission refuses such a call before
			throw SignRestException::fromCode(ErrorCode::B2eAccessDenied);
		}

		$templates = new DtoCollection(TemplateDto::class);
		foreach ($result->items as $item)
		{
			$templates->add(self::createTemplateDto($item));
		}

		return new ListResponse($templates);
	}

	/**
	 * @param string $language language of the state names in the answer
	 *
	 * @throws RestException
	 */
	public function send(SendByTemplateRequest $request, int $currentUserId, string $language): GetResponse
	{
		$this->checkTariff();

		$sendRequest = (new PrepareTemplateSendRequest(
			templateUid: $request->templateUid,
			signerUserId: $request->signerUserId,
			responsibleUserId: $request->responsibleUserId,
			currentUserId: $currentUserId,
			accessControllerFactory: $this->accessControllerFactory,
			isActiveEmployee: $this->isActiveEmployee,
		))->launch();
		if (!$sendRequest instanceof TemplateSendRequestResult)
		{
			throw $this->exceptionMapper->toRestException($sendRequest);
		}

		$memberList = (new PrepareMemberListForTemplateSend(
			signerUserIdList: [$sendRequest->signerUserId],
			companyId: null,
		))->launch();
		if (!$memberList instanceof PrepareMemberListForTemplateSendResult)
		{
			throw $this->exceptionMapper->toRestException($memberList);
		}

		$sent = (new Send(
			template: $sendRequest->template,
			responsibleUserId: $sendRequest->responsibleUserId,
			sendFromUserId: $currentUserId,
			memberList: $memberList->members,
			externalId: $request->externalSettings['externalId'] ?? null,
			externalDate: self::toSiteDateTime($request->externalSettings['externalDateCreate'] ?? null),
			documentService: $this->documentService,
			assignSmartDocumentToResponsible: true,
		))->launch();
		if (!$sent instanceof SendResult)
		{
			throw $this->exceptionMapper->toRestException($sent);
		}

		return new GetResponse($this->answerSentDocument($sent->newDocument, $language));
	}

	/**
	 * The document is started by now, and the core keeps only a successful answer for a repeat with the
	 * same Idempotency-Key: a refusal here would have the repeat send a second document. So a failure to
	 * read the document back reduces the answer to what the send knows itself, and sign.b2e.document.get
	 * reads the members. The log gets the kind and the place of the failure, its text may carry personal data.
	 */
	private function answerSentDocument(Item\Document $sentDocument, string $language): SentDocumentDto
	{
		try
		{
			return ($this->readSentDocument)($sentDocument, $language);
		}
		catch (\Throwable $failure)
		{
			$this->logger->error(
				'The answer of the sent document {documentUid} is reduced to its uid and state:'
				. ' reading it back failed with {exceptionClass} at {file}:{line}',
				[
					'documentUid' => (string)$sentDocument->uid,
					'exceptionClass' => $failure::class,
					'file' => $failure->getFile(),
					'line' => $failure->getLine(),
				],
			);
		}

		$status = (string)$sentDocument->status;

		return SentDocumentDto::withoutMembers(
			(string)$sentDocument->uid,
			new SignDocumentState(
				code: RestDocumentStatus::getDocumentStatusCode($status),
				name: RestDocumentStatus::getDocumentStatusName($status, $language),
			),
		);
	}

	/**
	 * @throws RestException
	 */
	private function checkTariff(): void
	{
		if (($this->isB2eRestrictedInCurrentTariff)())
		{
			throw SignRestException::fromCode(ErrorCode::B2eTariffRestricted);
		}

		$result = ($this->checkLicense)();
		if ($result->isSuccess())
		{
			return;
		}

		foreach ($result->getErrors() as $error)
		{
			if ($error->getCode() === self::LICENSE_LIMITATIONS_ERROR_CODE)
			{
				throw SignRestException::fromCode(ErrorCode::B2eTariffRestricted);
			}
		}

		throw $this->exceptionMapper->toRestException($result);
	}

	/**
	 * The answer is read back the way sign.b2e.document.get reads the document, so a client parses
	 * the answer of the send and of every later poll alike.
	 */
	private static function readSentDocument(Item\Document $sentDocument, string $language): SentDocumentDto
	{
		$container = Container::instance();
		$document = $container->getDocumentRepository()->getByUid((string)$sentDocument->uid);
		if ($document === null)
		{
			throw new Main\SystemException("The sent document {$sentDocument->uid} is not found");
		}

		$members = $container->getMemberRepository()->listByDocumentId((int)$document->id);
		$response = new PrepareDocumentSendResponse($document, $members, $language);
		$response->launch();

		return SentDocumentDto::fromSignDocumentResponse($response->responseData);
	}

	/**
	 * @param array{
	 *     uid: string,
	 *     title: string,
	 *     companyId: ?int,
	 *     companyName: ?string,
	 *     regionDocumentType: ?string,
	 * } $item
	 */
	private static function createTemplateDto(array $item): TemplateDto
	{
		$template = new TemplateDto();
		$template->uid = $item['uid'];
		$template->title = $item['title'];
		$template->companyId = $item['companyId'];
		$template->companyName = $item['companyName'];
		$template->regionDocumentType = $item['regionDocumentType'];

		return $template;
	}

	/**
	 * Send takes the date in the format of the site and stores it as the server time it reads. The date
	 * and the time are kept as the client wrote them, so the offset of the client does not move the day.
	 */
	private static function toSiteDateTime(?string $atomDate): ?string
	{
		if ($atomDate === null)
		{
			return null;
		}

		$date = \DateTimeImmutable::createFromFormat('!' . \DateTimeInterface::ATOM, $atomDate);
		if ($date === false)
		{
			throw new \InvalidArgumentException('The request passes the date in the ATOM format only');
		}

		return $date->format(Main\Type\DateTime::getFormat());
	}
}
