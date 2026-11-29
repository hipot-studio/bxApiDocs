<?php

namespace Bitrix\Sign\Operation;

use Bitrix\Main;

use Bitrix\Sign\Item;
use Bitrix\Sign\Repository;
use Bitrix\Sign\Service;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Type\DocumentScenario;
use Bitrix\Sign\Service\Sign\Wizard\AcceptedDocumentGuard;
use Bitrix\Sign\Service\Sign\Wizard\DocumentMutationContext;

class CloneBlankForDocument implements Contract\Operation
{
	public function __construct(
		private readonly Item\Document $document,
		private ?Repository\DocumentRepository $documentRepository = null,
		private ?Repository\BlankRepository $blankRepository = null,
		private ?Repository\BlockRepository $blockRepository = null,
		private ?Repository\Blank\ResourceRepository $resourceRepository = null,
		private ?Repository\FileRepository $fileRepository = null,
		private readonly ?DocumentMutationContext $mutationContext = null,
		private readonly ?AcceptedDocumentGuard $acceptedDocumentGuard = null,
	)
	{
		$this->documentRepository ??= Service\Container::instance()->getDocumentRepository();
		$this->blankRepository ??= Service\Container::instance()->getBlankRepository();
		$this->blockRepository ??= Service\Container::instance()->getBlockRepository();
		$this->resourceRepository ??= Service\Container::instance()->getBlankResourceRepository();
		$this->fileRepository ??= Service\Container::instance()->getFileRepository();
	}

	public function getDocument(): Item\Document
	{
		return $this->document;
	}

	public function launch(): Main\Result
	{
		$result = new Main\Result();

		if (!$this->document->id)
		{
			return $result->addError(new Main\Error("Document not found"));
		}

		if (!$this->document->blankId)
		{
			return $result->addError(new Main\Error("Document item field `blankId` is empty"));
		}

		$blank = $this->blankRepository->getById($this->document->blankId);
		if (!$blank)
		{
			return $result->addError(new Main\Error("Blank not found"));
		}

		if (DocumentScenario::isB2EScenario($this->document->scenario))
		{
			$blank->title = $this->document->title;
		}

		$resource = $this->resourceRepository->getFirstByBlankId($blank->id);
		$copiedFile = $resource === null ? null : $this->fileRepository->copyById($resource->fileId);
		$mutationContext = $this->mutationContext;
		if ($copiedFile?->id !== null && $mutationContext !== null && $this->acceptedDocumentGuard !== null)
		{
			$detailsResult = $this->acceptedDocumentGuard->updateDocumentMutationDetails(
				$mutationContext,
				['ownedFileId' => $copiedFile->id],
			);
			if (!$detailsResult->isSuccess())
			{
				$this->fileRepository->deleteByIds([$copiedFile->id]);

				return $detailsResult;
			}
			$mutationContext = $detailsResult->getData()['context'];
		}
		$write = function() use ($blank, $resource, $copiedFile): Main\Result {
			$oldBlankId = $blank->id;
			$blank->forTemplate = $blank->forTemplate || $this->document->isTemplated();
			$result = $this->blankRepository->clone($blank);
			if (!$result->isSuccess())
			{
				return $result;
			}
			$blank->id = $result->getId();
			if ($resource !== null)
			{
				if ($copiedFile && $copiedFile->id !== null && $blank->id !== null)
				{
					$resource = new Item\Blank\Resource(
						null,
						$blank->id,
						$copiedFile->id,
					);
					$resourceAddResult = $this->resourceRepository->add($resource);
					if (!$resourceAddResult->isSuccess())
					{
						return $result->addErrors($resourceAddResult->getErrors());
					}
				}
			}

			$result = $this->copyBlocks($blank, $oldBlankId);
			if (!$result->isSuccess())
			{
				return $result;
			}

			$this->document->blankId = $blank->id;

			return $this->documentRepository->update($this->document);
		};
		try
		{
			$result = $mutationContext !== null && $this->acceptedDocumentGuard !== null
				? $this->acceptedDocumentGuard->withDocumentMutationContextLocks($mutationContext, $write)
				: $write();
		}
		catch (\Throwable $exception)
		{
			if ($copiedFile?->id !== null)
			{
				$this->fileRepository->deleteByIds([$copiedFile->id]);
			}

			throw $exception;
		}
		if (!$result->isSuccess() && $copiedFile?->id !== null)
		{
			$this->fileRepository->deleteByIds([$copiedFile->id]);
		}

		return $result;
	}

	private function copyBlocks(Item\Blank $newBlank, int $oldBlankId): Main\Result
	{
		$blockCollection = $this->blockRepository->getCollectionByBlankId($oldBlankId);
		if ($blockCollection->isEmpty())
		{
			return new Main\Result();
		}

		foreach ($blockCollection as $block)
		{
			$block->id = null;
			$block->blankId = $newBlank->id;
		}

		return $this->blockRepository->addCollection($blockCollection);
	}
}
