<?php

namespace Bitrix\Sign\Service\Sign\Document;

use Bitrix\Main;
use Bitrix\Main\Result;
use Bitrix\Sign\Item;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Type;
use Bitrix\Sign\Service;
use Bitrix\Sign\Type\DocumentScenario;
use Bitrix\Sign\Service\Sign\Wizard\AcceptedDocumentGuard;
use Bitrix\Sign\Service\Sign\Wizard\DocumentMutationContext;

class ProviderCodeService
{
	private const UPDATE_BATCH_SIZE = 100;
	private const MAX_UPDATE_DOCUMENT_COUNT = 200;
	private readonly DocumentRepository $documentRepository;
	private readonly Service\Api\B2e\ProviderCodeService $apiProviderCodeService;
	private readonly AcceptedDocumentGuard $acceptedDocumentGuard;

	public function __construct(
		?DocumentRepository $documentRepository = null,
		?Service\Api\B2e\ProviderCodeService $apiProviderCodeService = null,
		?AcceptedDocumentGuard $acceptedDocumentGuard = null,
	)
	{
		$container = Service\Container::instance();
		$this->documentRepository = $documentRepository ?? $container->getDocumentRepository();
		$this->apiProviderCodeService = $apiProviderCodeService ?? $container->getApiProviderCodeService();
		$this->acceptedDocumentGuard = $acceptedDocumentGuard ?? new AcceptedDocumentGuard();
	}

	public function loadByDocument(Item\Document $document): Main\Result
	{
		return $this->loadByDocumentForOperation($document, null);
	}

	public function loadByDocumentForWizardOperation(int $wizardOperationId, Item\Document $document): Main\Result
	{
		return $this->loadByDocumentForOperation($document, $wizardOperationId);
	}

	public function loadByDocumentForMutation(
		DocumentMutationContext $context,
		Item\Document $document,
	): Main\Result
	{
		return $this->loadByDocumentForOperation($document, $context->wizardOperationId, $context);
	}

	private function loadByDocumentForOperation(
		Item\Document $document,
		?int $wizardOperationId,
		?DocumentMutationContext $mutationContext = null,
	): Main\Result
	{
		if ($document->providerCode !== null)
		{
			return new Main\Result();
		}
		if (!DocumentScenario::isB2eScenarioByDocument($document))
		{
			return (new Main\Result())->addError(new Main\Error("Cant load provider info. Document is not B2E"));
		}

		$companyUid = $document->companyUid;
		if ($companyUid === null)
		{
			return (new Main\Result())->addError(new Main\Error("Cant load provider info. Company uid is not set"));
		}
		if ($mutationContext !== null)
		{
			$lease = $this->acceptedDocumentGuard->withDocumentMutationContextLocks(
				$mutationContext,
				static fn(): Main\Result => new Main\Result(),
			);
			if (!$lease->isSuccess())
			{
				return $lease;
			}
		}

		$providerCode = $this->apiProviderCodeService->loadProviderCode($companyUid);
		if ($providerCode === null)
		{
			return (new Main\Result())->addError(new Main\Error("Cant load provider info. Provider code is not set"));
		}
		$providerCode = Type\ProviderCode::createFromProviderLikeString($providerCode);
		if ($providerCode === null)
		{
			return (new Main\Result())->addError(new Main\Error("Cant load provider info. Provider code is not valid"));
		}

		if ($document->id === null)
		{
			return (new Main\Result())->addError(new Main\Error('Cant load provider info. Document is not saved'));
		}
		$write = fn(): Main\Result => $this->saveLoadedProviderCode(
			$document->id,
			$companyUid,
			$providerCode,
		);

		$result = $mutationContext !== null
			? $this->acceptedDocumentGuard->withDocumentMutationContextLocks($mutationContext, $write)
			: ($wizardOperationId === null
				? $this->acceptedDocumentGuard->withDocumentLocks([$document->id], $write)
				: $this->acceptedDocumentGuard->withAcceptedDocumentLocks($wizardOperationId, [$document->id], $write));
		$current = $result->getData()['document'] ?? null;
		if ($result->isSuccess() && $current instanceof Item\Document)
		{
			$document->providerCode = $current->providerCode;
		}

		return $result;
	}

	private function saveLoadedProviderCode(int $documentId, string $companyUid, string $providerCode): Main\Result
	{
		$document = $this->documentRepository->getById($documentId);
		if (
			$document === null
			|| $document->providerCode !== null
			|| $document->companyUid !== $companyUid
			|| !DocumentScenario::isB2eScenarioByDocument($document)
		)
		{
			return (new Main\Result())->addError(new Main\Error('Cant load provider info. Document changed'));
		}

		$document->providerCode = $providerCode;

		$result = $this->documentRepository->update($document);
		if ($result->isSuccess())
		{
			$result->setData($result->getData() + ['document' => $document]);
		}

		return $result;
	}

	public function updateProviderCode(Item\Document $document, string $providerCode): Result
	{
		$validationResult = $this->validateProviderCode($providerCode);
		if (!$validationResult->isSuccess())
		{
			return $validationResult;
		}

		if ($document->companyUid === null)
		{
			$document->providerCode = $providerCode;

			return $this->documentRepository->update($document);
		}
		$companyUid = $document->companyUid;

		return $this->acceptedDocumentGuard->withProviderCompanyLock(
			$companyUid,
			function() use ($document, $companyUid, $providerCode): Result {
				$editableResult = $this->acceptedDocumentGuard->checkEditable($document);
				if (!$editableResult->isSuccess())
				{
					return $editableResult;
				}

				return $this->updateCompanyDocumentsInBatches($companyUid, $providerCode);
			},
		);
	}

	private function updateCompanyDocumentsInBatches(
		string $companyUid,
		string $providerCode,
	): Result
	{
		$afterId = 0;
		$documentCount = 0;
		do
		{
			$limit = min(self::UPDATE_BATCH_SIZE, self::MAX_UPDATE_DOCUMENT_COUNT - $documentCount);
			$batch = $this->documentRepository->listIdsForProviderUpdateByCompanyUidAfterId(
				$companyUid,
				$providerCode,
				$afterId,
				$limit,
			);
			if ($batch === [])
			{
				break;
			}
			$documentCount += count($batch);
			$afterId = max($batch);
			$editableDocumentIds = $this->acceptedDocumentGuard
				->filterEditableDocumentIdsUnderProviderCompanyLock($batch)
			;
			if ($editableDocumentIds === [])
			{
				continue;
			}
			$result = $this->acceptedDocumentGuard->withDocumentLocks(
				$editableDocumentIds,
				function() use ($companyUid, $providerCode, $editableDocumentIds): Result {
					$currentIds = $this->documentRepository->filterIdsForProviderUpdate(
						$companyUid,
						$providerCode,
						$editableDocumentIds,
					);

					return $this->documentRepository->updateProviderCodeToDocumentsByIds(
						$currentIds,
						$providerCode,
					);
				},
			);
			if (!$result->isSuccess())
			{
				return $result;
			}
		}
		while ($documentCount < self::MAX_UPDATE_DOCUMENT_COUNT && count($batch) === $limit);

		return new Result();
	}

	/**
	 * Writes the provider code of exactly one document, without the document status guard.
	 *
	 * @internal the status guard lives in the entry point of the domain, so a caller outside it would
	 *           write the code of a document that may no longer be changed.
	 *
	 * @see \Bitrix\Sign\Service\Sign\DocumentService::modifyProviderCodeForSingleDocument() guarded entry point.
	 * @see self::updateProviderCode() spreads the code over the company documents instead.
	 */
	public function updateProviderCodeToDocument(Item\Document $document, string $providerCode): Result
	{
		$validationResult = $this->validateProviderCode($providerCode);
		if (!$validationResult->isSuccess())
		{
			return $validationResult;
		}

		$document->providerCode = $providerCode;

		return $this->documentRepository->update($document);
	}

	private function validateProviderCode(string $providerCode): Result
	{
		return Type\ProviderCode::isValid($providerCode)
			? new Result()
			: (new Result())->addError(new Main\Error("Invalid provider code. `$providerCode`"));
	}
}
