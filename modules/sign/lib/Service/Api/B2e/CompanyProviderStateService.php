<?php

namespace Bitrix\Sign\Service\Api\B2e;

use Bitrix\Main;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Item\Api\Company\ProviderStateListRequest;
use Bitrix\Sign\Item\Api\Company\ProviderStateListResponse;
use Bitrix\Sign\Service;

class CompanyProviderStateService
{
	public function __construct(
		private readonly Service\ApiService $api,
		private readonly Contract\Serializer $serializer,
	)
	{
	}

	public function list(array $companyUids): ProviderStateListResponse
	{
		$result = new Main\Result();

		if (empty($companyUids))
		{
			$result->addError(new Main\Error('Request: field `companyUids` is empty'));
		}

		if ($result->isSuccess())
		{
			$result = $this->api->post(
				'v1/b2e.company.provider.getStates',
				$this->serializer->serialize(new ProviderStateListRequest($companyUids)),
			);
		}

		$data = $result->getData();
		$response = new ProviderStateListResponse(
			results: $data['results'] ?? [],
		);

		return $response->addErrors($result->getErrors());
	}
}
