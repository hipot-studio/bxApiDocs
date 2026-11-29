<?php

namespace Bitrix\Sign\Operation;

use Bitrix\Main;
use Bitrix\Sign\Contract\Operation;
use Bitrix\Sign\Repository\RequiredFieldRepository;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Service\Api\B2e\ProviderFieldsService;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Placeholder\Restriction\RequiredFieldRegistrationCache;
use Bitrix\Sign\Service\Result\Sign\Block\B2eRequiredFieldsResult;

class GetRequiredFieldsWithCache implements Operation
{
	private readonly RequiredFieldRepository $requiredFieldRepository;
	private readonly ProviderFieldsService $providerFieldsService;
	private readonly RequiredFieldRegistrationCache $requiredFieldRegistrationCache;
	private readonly DocumentRepository $documentRepository;

	public function __construct(
		private readonly int $documentId,
		private readonly string $companyUid,
		?RequiredFieldRepository $requiredFieldRepository = null,
		?ProviderFieldsService $providerFieldsService = null,
		?RequiredFieldRegistrationCache $requiredFieldRegistrationCache = null,
		?DocumentRepository $documentRepository = null,
	)
	{
		$container = Container::instance();
		$this->requiredFieldRepository = $requiredFieldRepository ?? $container->getRequiredFieldRepository();
		$this->providerFieldsService = $providerFieldsService ?? $container->getApiB2eProviderFieldsService();
		$this->requiredFieldRegistrationCache = $requiredFieldRegistrationCache ?? new RequiredFieldRegistrationCache();
		$this->documentRepository = $documentRepository ?? $container->getDocumentRepository();
	}

	public function launch(): B2eRequiredFieldsResult|Main\Result
	{
		$collection = $this->requiredFieldRepository
			->listByDocumentId($this->documentId)
			->convertToRequiredFieldCollection()
		;
		if (!$collection->isEmpty())
		{
			return new B2eRequiredFieldsResult($collection);
		}

		$document = $this->documentRepository->getById($this->documentId);
		$origin = $document === null ? null : clone $document;
		$generation = null;
		if ($this->requiredFieldRegistrationCache->supportsGeneration())
		{
			try
			{
				$generation = $this->requiredFieldRegistrationCache->beginRefresh($this->documentId);
			}
			catch (\Throwable)
			{
				$generation = null;
			}
			if ($generation === null)
			{
				return (new Main\Result())->addError(new Main\Error(
					'Could not start required fields refresh', 'SIGN_REQUIRED_FIELDS_REFRESH_FAILED',
				));
			}
		}
		$apiResult = $this->providerFieldsService->loadRequiredFields($this->companyUid);

		if ($apiResult instanceof B2eRequiredFieldsResult)
		{
			$replaceResult = $this->requiredFieldRepository
				->replaceRequiredItemsCollectionForDocumentId($apiResult->collection, $this->documentId)
			;
			if ($generation !== null && $replaceResult->isSuccess() && $apiResult->isSuccess() && $apiResult->hasCompleteResponse()
				&& $origin !== null && $origin->companyUid === $this->companyUid)
			{
				$this->requiredFieldRegistrationCache->publish($origin, $apiResult->collection, $generation);
			}
		}

		return $apiResult;
	}
}
