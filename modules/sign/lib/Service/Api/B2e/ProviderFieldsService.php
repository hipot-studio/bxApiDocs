<?php

namespace Bitrix\Sign\Service\Api\B2e;

use Bitrix\Main\Result;
use Bitrix\Sign\Item\B2e\RequiredFieldsCollection;
use Bitrix\Sign\Service\ApiService;
use Bitrix\Sign\Service\Result\Sign\Block\B2eRequiredFieldsResult;
use Bitrix\Sign\Type\FieldType;
use Bitrix\Sign\Type\Member\Role;

class ProviderFieldsService
{
	public function __construct(private readonly ApiService $api) {}

	public function loadRequiredFields(string $companyUid): Result
	{
		$apiResult = $this->api->get('v1/b2e.provider.getFields?' . http_build_query([
			'uid' => $companyUid,
		]));
		if (!$apiResult->isSuccess())
		{
			return (new Result())->addErrors($apiResult->getErrors());
		}

		$rawFields = $apiResult->getData()['fields'] ?? null;
		$completeResponse = $this->isCompleteResponse($rawFields);
		$decodedFields = (array)($rawFields ?? []);
		$fields = RequiredFieldsCollection::createFromJsonArray($decodedFields);

		return new B2eRequiredFieldsResult($fields, $completeResponse);
	}

	private function isCompleteResponse(mixed $fields): bool
	{
		if (!is_array($fields))
		{
			return false;
		}
		foreach ($fields as $field)
		{
			if (!is_array($field)
				|| !is_string($field['type'] ?? null)
				|| !in_array($field['type'], FieldType::getAll(), true)
				|| !is_string($field['role'] ?? null)
				|| !Role::isValid($field['role'])
				|| (array_key_exists('required', $field) && !is_bool($field['required'])))
			{
				return false;
			}
		}

		return true;
	}
}
