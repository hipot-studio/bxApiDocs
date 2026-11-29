<?php

namespace Bitrix\Sign\Operation\Rest;

use Bitrix\Sign\Access\AccessController;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Connector\Crm\MyCompany;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Item;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Result\Operation\Rest\DescribeSendableTemplatesResult;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\Member\EntityType;
use Bitrix\Sign\Type\Member\Role;
use Psr\Log\LoggerInterface;

/**
 * Sendable company templates in the form of sign.b2e.template.list, checked once more in one batch; a template
 * failing the check is dropped and logged. The controller must serve templates alone: it caches verdicts by id.
 */
final class DescribeSendableTemplates implements Contract\Operation
{
	private readonly DocumentRepository $documentRepository;
	private readonly MemberRepository $memberRepository;
	private readonly LoggerInterface $logger;

	/**
	 * @param list<Item\Document\Template> $templates
	 */
	public function __construct(
		private readonly array $templates,
		private readonly AccessController $templateAccessController,
		private readonly int $userId,
		?DocumentRepository $documentRepository = null,
		?MemberRepository $memberRepository = null,
		?LoggerInterface $logger = null,
	)
	{
		$container = Container::instance();

		$this->documentRepository = $documentRepository ?? $container->getDocumentRepository();
		$this->memberRepository = $memberRepository ?? $container->getMemberRepository();
		$this->logger = $logger ?? $container->getLogger('Operation');
	}

	public function launch(): DescribeSendableTemplatesResult
	{
		if ($this->templates === [])
		{
			return new DescribeSendableTemplatesResult([], []);
		}

		$readableIds = $this->templateAccessController->filterAccessibleIds(
			[ActionDictionary::ACTION_B2E_TEMPLATE_READ],
			$this->templates,
		);

		$templates = [];
		$droppedIds = [];
		foreach ($this->templates as $template)
		{
			if (isset($readableIds[$template->id]))
			{
				$templates[] = $template;
			}
			else
			{
				$droppedIds[] = (int)$template->id;
			}
		}

		$this->logDropped($droppedIds);
		if ($templates === [])
		{
			return new DescribeSendableTemplatesResult([], $droppedIds);
		}

		$documentsByTemplateId = $this->mapDocumentsByTemplateId($templates);
		$companyIdsByDocumentId = $this->mapCompanyIdsByDocumentId($documentsByTemplateId);
		$companyNamesById = $this->mapCompanyNamesById($companyIdsByDocumentId);

		$items = [];
		foreach ($templates as $template)
		{
			$document = $documentsByTemplateId[$template->id] ?? null;
			$companyId = $document === null ? null : ($companyIdsByDocumentId[$document->id] ?? null);

			$items[(int)$template->id] = [
				'uid' => (string)$template->uid,
				'title' => $template->title,
				'companyId' => $companyId,
				'companyName' => $companyId === null ? null : ($companyNamesById[$companyId] ?? null),
				'regionDocumentType' => $document?->regionDocumentType,
			];
		}

		return new DescribeSendableTemplatesResult($items, $droppedIds);
	}

	/**
	 * @param list<int> $droppedIds
	 */
	private function logDropped(array $droppedIds): void
	{
		if ($droppedIds === [])
		{
			return;
		}

		$this->logger->warning(
			'Templates {templateIds} passed the permission filter of the query'
			. ' and failed the access check of user {userId}',
			[
				'templateIds' => implode(', ', $droppedIds),
				'userId' => $this->userId,
			],
		);
	}

	/**
	 * @param list<Item\Document\Template> $templates
	 *
	 * @return array<int, Item\Document>
	 */
	private function mapDocumentsByTemplateId(array $templates): array
	{
		$templateIds = array_map(static fn(Item\Document\Template $template): int => (int)$template->id, $templates);

		$documents = [];
		foreach ($this->documentRepository->listByTemplateIds($templateIds) as $document)
		{
			if ($document->templateId !== null)
			{
				$documents[$document->templateId] = $document;
			}
		}

		return $documents;
	}

	/**
	 * The company of a template is the one its representative signs for; a representative chosen by a role
	 * of the structure keeps the company in the same place.
	 *
	 * @param array<int, Item\Document> $documents
	 *
	 * @return array<int, int> company ids by document id
	 */
	private function mapCompanyIdsByDocumentId(array $documents): array
	{
		$documentIds = array_map(static fn(Item\Document $document): int => (int)$document->id, $documents);
		$assignees = $this->memberRepository->listByDocumentIdListAndRoles(
			array_values($documentIds),
			[Role::ASSIGNEE],
			loadEntityNames: false,
		);

		$companyIds = [];
		foreach ($assignees as $assignee)
		{
			$isCompany = in_array($assignee->entityType, [EntityType::COMPANY, EntityType::ROLE], true);
			if ($isCompany && (int)$assignee->entityId > 0)
			{
				$companyIds[(int)$assignee->documentId] = (int)$assignee->entityId;
			}
		}

		return $companyIds;
	}

	/**
	 * @param array<int, int> $companyIds
	 *
	 * @return array<int, string>
	 */
	private function mapCompanyNamesById(array $companyIds): array
	{
		$companyIds = array_values(array_unique($companyIds));
		if ($companyIds === [])
		{
			// the connector given no ids answers with every own company of the portal
			return [];
		}

		$names = [];
		foreach (MyCompany::listItems(inIds: $companyIds) as $company)
		{
			$names[(int)$company->id] = $company->name;
		}

		return $names;
	}
}
