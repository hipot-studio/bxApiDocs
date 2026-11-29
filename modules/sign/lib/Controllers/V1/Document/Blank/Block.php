<?php

namespace Bitrix\Sign\Controllers\V1\Document\Blank;

use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Blanks;
use Bitrix\Sign\Blanks\Block\Factory;
use Bitrix\Sign\Serializer\ItemPropertyJsonSerializer;
use Bitrix\Sign\Service;
use Bitrix\Sign\Service\Placeholder\Restriction\PlaceholderRestrictionService;
use Bitrix\Sign\Service\Placeholder\Restriction\ScenarioContext;
use Bitrix\Sign\Service\Sign\Wizard\AcceptedDocumentGuard;
use Bitrix\Sign\Service\Sign\Wizard\DocumentMutationContext;
use Bitrix\Sign\Repository;
use Bitrix\Sign\Operation;
use Bitrix\Sign\Item;
use Bitrix\Sign\Internal;
use Bitrix\Sign\Attribute;
use Bitrix\Main;
use Bitrix\Sign\Type;
use Bitrix\Sign\Type\Access\AccessibleItemType;
use Bitrix\Sign\Type\Access\ItemIdentifierType;
use Bitrix\Sign\Compatibility\FrontendBlockParty;

class Block extends \Bitrix\Sign\Engine\Controller
{
	private Service\Sign\BlockService $blockService;

	private Repository\DocumentRepository $documentRepository;
	private Repository\BlankRepository $blankRepository;
	private Repository\MemberRepository $memberRepository;
	private ItemPropertyJsonSerializer $itemPropertyJsonSerializer;
	private PlaceholderRestrictionService $placeholderRestrictionService;
	private AcceptedDocumentGuard $acceptedDocumentGuard;
	private readonly Service\Sign\Document\SourceMutationLock $sourceMutationLock;

	public function __construct(
		?Main\Request $request = null,
		?AcceptedDocumentGuard $acceptedDocumentGuard = null,
		?Service\Sign\Document\SourceMutationLock $sourceMutationLock = null,
	)
	{
		$this->blockService = Service\Container::instance()->getSignBlockService();
		$this->blankRepository = Service\Container::instance()->getBlankRepository();
		$this->documentRepository = Service\Container::instance()->getDocumentRepository();
		$this->memberRepository = Service\Container::instance()->getMemberRepository();
		$this->itemPropertyJsonSerializer = new ItemPropertyJsonSerializer();
		$this->placeholderRestrictionService = Service\Container::instance()->getPlaceholderRestrictionService();
		$this->acceptedDocumentGuard = $acceptedDocumentGuard ?? new AcceptedDocumentGuard();
		$this->sourceMutationLock = $sourceMutationLock ?? new Service\Sign\Document\SourceMutationLock();

		parent::__construct($request);
	}

	#[Attribute\Access\LogicOr(
		new Attribute\ActionAccess(
			permission: ActionDictionary::ACTION_DOCUMENT_EDIT,
			itemType: AccessibleItemType::DOCUMENT,
			itemIdOrUidRequestKey: 'documentUid',
			identifiedBy: ItemIdentifierType::DOCUMENT_UID,
		),
		new Attribute\ActionAccess(
			permission: ActionDictionary::ACTION_B2E_DOCUMENT_EDIT,
			itemType: AccessibleItemType::DOCUMENT,
			itemIdOrUidRequestKey: 'documentUid',
			identifiedBy: ItemIdentifierType::DOCUMENT_UID,
		),
	)]
	public function saveAction(string $documentUid, array $blocks): array
	{
		$document = $this->documentRepository->getByUid($documentUid);
		if (!$document)
		{
			$this->addError(new Main\Error('Document not found'));
			return [];
		}

		if (!$document->blankId)
		{
			$this->addError(new Main\Error('Blank is not assigned'));
			return [];
		}

		if ($document->id !== null && $this->acceptedDocumentGuard->isOrdinaryB2BDocument($document->id))
		{
			$result = $this->sourceMutationLock->run(
				(string)$document->uid,
				fn(): Main\Result => $this->acceptedDocumentGuard->withOrdinaryB2BDocumentLocks(
					$document->id,
					fn(): Main\Result => $this->saveBlocksByDocumentUid($documentUid, $blocks),
				),
			);
			if (!$result->isSuccess())
			{
				$this->addErrors($result->getErrors());
			}

			return [];
		}

		$begin = $this->beginBlocksMutation($document, $blocks);
		if (!$begin->isSuccess())
		{
			$this->addErrors($begin->getErrors());

			return [];
		}
		/** @var DocumentMutationContext $context */
		$context = $begin->getData()['context'];
		try
		{
			$result = $this->saveBlocksByDocumentUid($documentUid, $blocks, $context);
		}
		catch (\Throwable $exception)
		{
			$this->acceptedDocumentGuard->finalizeDocumentMutationContext(
				$context,
				static fn(): Main\Result => new Main\Result(),
			);

			throw $exception;
		}
		$finish = $this->acceptedDocumentGuard->finalizeDocumentMutationContext(
			$context,
			static fn(): Main\Result => new Main\Result(),
		);
		if (!$finish->isSuccess())
		{
			$result->addErrors($finish->getErrors());
		}
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());
		}

		return [];
	}

	private function beginBlocksMutation(Item\Document $document, array $blocks): Main\Result
	{
		$details = [
			'documentUid' => (string)$document->uid,
			'requestKey' => hash('sha256', serialize($blocks)),
		];
		$begin = $this->acceptedDocumentGuard->beginDocumentMutation(
			(int)$document->id,
			DocumentMutationContext::KIND_BLOCKS,
			$details,
		);
		if (
			$begin->isSuccess()
			|| $begin->getError()?->getCode() !== AcceptedDocumentGuard::ERROR_DOCUMENT_MUTATION_PENDING
		)
		{
			return $begin;
		}

		$recovery = $this->acceptedDocumentGuard->recoverDocumentMutation(
			(int)$document->id,
			function(int $documentId, string $token, DocumentMutationContext $context) use ($document): Main\Result {
				if (
					$context->kind !== DocumentMutationContext::KIND_BLOCKS
					|| ($context->details['documentUid'] ?? null) !== $document->uid
				)
				{
					return (new Main\Result())->addError(new Main\Error('Block mutation requires manual reconciliation'));
				}
				$ownedFileId = (int)($context->details['ownedFileId'] ?? 0);
				if ($ownedFileId < 1)
				{
					return (new Main\Result())->setData(['retryAllowed' => true]);
				}
				$current = $this->documentRepository->getById($documentId);
				$resource = Internal\Blank\ResourceTable::query()
					->setSelect(['BLANK_ID'])
					->where('FILE_ID', $ownedFileId)
					->setLimit(1)
					->fetch()
				;
				if ($current?->blankId !== null && (int)($resource['BLANK_ID'] ?? 0) === $current->blankId)
				{
					return (new Main\Result())->setData(['resolved' => true]);
				}

				$cleanup = Service\Container::instance()->getFileRepository()->deleteByIds([$ownedFileId]);
				if (!$cleanup->isSuccess())
				{
					return $cleanup;
				}

				return (new Main\Result())->setData(['retryAllowed' => true]);
			},
			DocumentMutationContext::KIND_BLOCKS,
			$details,
		);
		if (!$recovery->isSuccess())
		{
			return $recovery;
		}
		if (($recovery->getData()['context'] ?? null) instanceof DocumentMutationContext)
		{
			return $recovery;
		}

		return $this->acceptedDocumentGuard->beginDocumentMutation(
			(int)$document->id,
			DocumentMutationContext::KIND_BLOCKS,
			$details,
		);
	}

	private function saveBlocksByDocumentUid(
		string $documentUid,
		array $blocks,
		?DocumentMutationContext $context = null,
	): Main\Result
	{
		$document = $this->documentRepository->getByUid($documentUid);
		if ($document === null)
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}
		if ($document->blankId === null)
		{
			return (new Main\Result())->addError(new Main\Error('Blank is not assigned'));
		}

		return $this->saveBlocks($document, $blocks, $context);
	}

	private function saveBlocks(
		Item\Document $document,
		array $blocks,
		?DocumentMutationContext $context = null,
	): Main\Result
	{
		if ($context !== null)
		{
			return $this->saveBlocksUnderLock($document, $blocks, $context);
		}
		if ($document->id === null)
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}

		$write = function() use ($document, $blocks): Main\Result {
			$current = $this->documentRepository->getById($document->id);
			if ($current === null)
			{
				return (new Main\Result())->addError(new Main\Error('Document not found'));
			}
			if ($current->blankId === null)
			{
				return (new Main\Result())->addError(new Main\Error('Blank is not assigned'));
			}

			return $this->saveBlocksUnderLock($current, $blocks, null);
		};

		return $this->acceptedDocumentGuard->isOrdinaryB2BDocument($document->id)
			? $this->acceptedDocumentGuard->withOrdinaryB2BDocumentLocks($document->id, $write)
			: $this->acceptedDocumentGuard->withDocumentLocks([$document->id], $write);
	}

	private function saveBlocksUnderLock(
		Item\Document $document,
		array $blocks,
		?DocumentMutationContext $context,
	): Main\Result
	{
		$result = new Main\Result();

		if ($this->documentRepository->getCountByBlankId($document->blankId) > 1)
		{
			$cloneResult = (new Operation\CloneBlankForDocument(
				$document,
				mutationContext: $context,
				acceptedDocumentGuard: $this->acceptedDocumentGuard,
			))->launch();
			if (!$cloneResult->isSuccess())
			{
				return $result->addErrors($cloneResult->getErrors());
			}
		}

		$blockCollection = new Item\BlockCollection();

		$requiredBlockDataKeys = ['code', 'party', 'position', 'style', 'data'];
		foreach ($blocks as $blockData)
		{
			foreach ($requiredBlockDataKeys as $key)
			{
				if (!array_key_exists($key, $blockData))
				{
					return $result->addError(new Main\Error("Block data must contains key: `{$key}`"));
				}
			}
			[
				'code' => $code,
				'party' => $party,
				'position' => $position,
				'style' => $style,
				'data' => $data,
			] = $blockData;

			try
			{
				/** @var Item\Block\Position $position */
				$position = (new ItemPropertyJsonSerializer())->deserialize((array)$position, Item\Block\Position::class);
			}
			catch (\Exception $exception)
			{
				return $result->addError(new Main\Error('Block position has invalid data'));
			}
			try
			{
				/** @var Item\Block\Style $style */
				$style = (new ItemPropertyJsonSerializer())->deserialize($style, Item\Block\Style::class);
			}
			catch (\Exception $exception)
			{
				return $result->addError(new Main\Error('Block style has invalid data'));
			}
			$frontendBlockService = $this->container->getFrontendBlockService();

			$blockCollection->add(new Item\Block(
				party: $frontendBlockService->calculateMemberParty((int)$party, $document),
				type: (new Factory())->getTypeByCode($code),
				code: $code,
				blankId: $document->blankId,
				position: $position,
				data: $data,
				id: null,
				style: $style,
				role: $frontendBlockService->getRole($party),
			));
		}

		$operation = new Operation\Block\RefillForBlank(
			$document->blankId,
			blockCollection: $blockCollection,
		);

		if ($context === null)
		{
			return $operation->launch();
		}

		return $this->acceptedDocumentGuard->transitionDocumentMutationStage(
			$context,
			DocumentMutationContext::KIND_BLOCKS,
			DocumentMutationContext::PHASE_LOCAL_COMMITTED,
			static fn(): Main\Result => $operation->launch(),
		);
	}

	#[Attribute\Access\LogicOr(
		new Attribute\ActionAccess(
			permission: ActionDictionary::ACTION_DOCUMENT_EDIT,
			itemType: AccessibleItemType::DOCUMENT,
			itemIdOrUidRequestKey: 'documentUid',
			identifiedBy: ItemIdentifierType::DOCUMENT_UID,
		),
		new Attribute\ActionAccess(
			permission: ActionDictionary::ACTION_B2E_DOCUMENT_EDIT,
			itemType: AccessibleItemType::DOCUMENT,
			itemIdOrUidRequestKey: 'documentUid',
			identifiedBy: ItemIdentifierType::DOCUMENT_UID,
		)
	)]
	public function loadDataAction(string $documentUid, array $blocks): array
	{
		$document = $this->documentRepository->getByUid($documentUid);
		if (!$document)
		{
			$this->addError(new Main\Error('Document not found'));
			return [];
		}
		$blank = $this->blankRepository->getById($document->blankId ?? 0);
		if (!$blank)
		{
			$this->addError(new Main\Error('Blank not found'));
			return [];
		}

		$blockFactory = new Factory();

		$result = [];
		$frontendBlockService = $this->container->getFrontendBlockService();
		foreach ($blocks as $block)
		{
			$frontendParty = $block['part'] ?? 0;
			$item = $blockFactory->makeItem(
				document: $document,
				code: $block['code'] ?? '',
				party: $frontendBlockService->calculateMemberParty((int)$frontendParty, $document),
				data: $block['data'] ?? null,
			);

			$result[] = [
				'data' => $item->data,
			];
		}

		return $result;
	}

	#[Attribute\Access\LogicOr(
		new Attribute\ActionAccess(
			permission: ActionDictionary::ACTION_DOCUMENT_EDIT,
			itemType: AccessibleItemType::DOCUMENT,
			itemIdOrUidRequestKey: 'documentUid',
			identifiedBy: ItemIdentifierType::DOCUMENT_UID,
		),
		new Attribute\ActionAccess(
			permission: ActionDictionary::ACTION_B2E_DOCUMENT_EDIT,
			itemType: AccessibleItemType::DOCUMENT,
			itemIdOrUidRequestKey: 'documentUid',
			identifiedBy: ItemIdentifierType::DOCUMENT_UID,
		)
	)]
	public function loadByDocumentAction(string $documentUid): array
	{
		$document = $this->documentRepository->getByUid($documentUid);
		if ($document === null)
		{
			$this->addError(new Main\Error('Document not found'));
			return [];
		}

		$loadResult = $this->blockService->loadBlocksAndDataByDocument($document);
		if (!$loadResult->isSuccess())
		{
			$this->addErrors($loadResult->getErrors());
			return [];
		}

		$blocks = $loadResult->getData()['blocks'] ?? new Item\BlockCollection();
		// The authoring gate of external blocks judges by the initiator axis only.
		$scenarioContext = ScenarioContext::fromAxes(initiatedByType: $document->initiatedByType);
		$blocks = $blocks->filter(
			fn(Item\Block $block) => $this->filterBlock($document, $block, $scenarioContext)
		);

		$result = [];

		$lastPartyMembersCount = $this->memberRepository->countByDocumentIdAndParty($document->id, $document->parties);
		foreach ($blocks as $block)
		{
			if (
				Type\DocumentScenario::isB2EScenario($document->scenario)
				&& $block->role === Type\Member\Role::SIGNER
				&& $lastPartyMembersCount > 1
			)
			{
				$block->data['text'] = '';
			}

			$frontendBlockService = $this->container->getFrontendBlockService();
			$result[] = [
				'id' => $block->id,
				'code' => $block->code,
				'data' => $block->data,
				'type' => $block->type,
				'party' => $frontendBlockService->getByRole($block->role),
				'style' => $block->style !== null ? $this->itemPropertyJsonSerializer->serialize($block->style) : null,
				'position' => $block->position !== null ? $this->itemPropertyJsonSerializer->serialize($block->position) : null,
			];
		}

		return $result;
	}

	private function filterBlock(
		Item\Document $document,
		Item\Block $block,
		ScenarioContext $scenarioContext
	): bool
	{
		if ($block->code === Type\BlockCode::B2E_HCMLINK_REFERENCE)
		{
			if (!$document->hcmLinkCompanyId)
			{
				return false;
			}

			$field = $block->data['field'] ?? null;
			if (empty($field))
			{
				return false;
			}

			$hcmLinkCompanyId = Service\Container::instance()
				->getHcmLinkFieldService()
				->extractCompanyIdFromFieldName($block->data['field'])
			;

			if (!$hcmLinkCompanyId)
			{
				return false;
			}

			return $document->hcmLinkCompanyId === $hcmLinkCompanyId;
		}
		elseif ($this->placeholderRestrictionService->isExternalBlockHidden($block->code, $scenarioContext))
		{
			return false;
		}

		return true;
	}
}
