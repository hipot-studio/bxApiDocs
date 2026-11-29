<?php

namespace Bitrix\Sign\Operation\Rest;

use Bitrix\Main;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Sign\Access\AccessController\AccessControllerFactory;
use Bitrix\Sign\Access\Permission\SignPermissionDictionary;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Repository\Document\TemplateRepository;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Result\Operation\Rest\ListSendableTemplatesResult;
use Bitrix\Sign\Result\Result;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Sign\Document\Template\AccessService;
use Psr\Log\LoggerInterface;

/**
 * A page of the company templates the current user may send a document from.
 *
 * The page is cut in SQL by the permission filter of the query, so the cost of a call does not depend
 * on the number of templates of the portal. The loaded templates are described by DescribeSendableTemplates
 * on an access controller of their own: a controller keeps its verdicts by id alone, and one that has
 * answered about a folder would answer the same for a template of that id.
 */
final class ListSendableTemplates implements Contract\Operation
{
	public const MAX_LIMIT = 50;

	private readonly int $limit;
	private readonly TemplateRepository $templateRepository;
	private readonly DocumentRepository $documentRepository;
	private readonly MemberRepository $memberRepository;
	private readonly AccessService $accessService;
	private readonly AccessControllerFactory $accessControllerFactory;
	private readonly LoggerInterface $logger;

	public function __construct(
		int $limit,
		private readonly int $offset,
		?TemplateRepository $templateRepository = null,
		?DocumentRepository $documentRepository = null,
		?MemberRepository $memberRepository = null,
		?AccessService $accessService = null,
		?AccessControllerFactory $accessControllerFactory = null,
		?LoggerInterface $logger = null,
	)
	{
		$container = Container::instance();

		$this->limit = min($limit, self::MAX_LIMIT);
		$this->templateRepository = $templateRepository ?? $container->getDocumentTemplateRepository();
		$this->documentRepository = $documentRepository ?? $container->getDocumentRepository();
		$this->memberRepository = $memberRepository ?? $container->getMemberRepository();
		// the service of the container keeps the user it has met first, and a deferred batch runs the calls of
		// several users in one process
		$this->accessService = $accessService ?? new AccessService();
		$this->accessControllerFactory = $accessControllerFactory ?? $container->getAccessControllerFactory();
		$this->logger = $logger ?? $container->getLogger('Operation');
	}

	public function launch(): Main\Result|ListSendableTemplatesResult
	{
		$userId = (int)CurrentUser::get()->getId();
		$accessController = $this->accessControllerFactory->createByUserId($userId);
		if ($accessController === null)
		{
			return Result::createByErrorData('No current user to list the templates for');
		}

		$page = $this->templateRepository->listSendableCompanyTemplates(
			$this->accessService->prepareQueryFilterByTemplatePermission(
				Query::filter(),
				SignPermissionDictionary::SIGN_B2E_TEMPLATE_READ,
			),
			$this->limit,
			$this->offset,
		);
		$described = (new DescribeSendableTemplates(
			$page->toArray(),
			$accessController,
			$userId,
			$this->documentRepository,
			$this->memberRepository,
			$this->logger,
		))->launch();

		return new ListSendableTemplatesResult(array_values($described->itemsByTemplateId));
	}
}
