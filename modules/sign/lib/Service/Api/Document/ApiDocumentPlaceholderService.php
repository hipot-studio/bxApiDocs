<?php

namespace Bitrix\Sign\Service\Api\Document;

use Bitrix\Main;
use Bitrix\Sign\Item;
use Bitrix\Sign\Service;

class ApiDocumentPlaceholderService
{
	private Service\ApiService $api;

	public function __construct(
		Service\ApiService $api,
	)
	{
		$this->api = $api;
	}

	public function getList(Item\Api\Document\Placeholder\ListRequest $request): Item\Api\Document\Placeholder\ListResponse
	{
		$result = $this->api->get(
			"v1/document.placeholder.list/$request->documentUid/",
		);

		$data = $result->getData();

		$response = new Item\Api\Document\Placeholder\ListResponse(
			$data ?? []
		);

		$response->addErrors($result->getErrors());

		return $response;
	}

	/** @return array<string, Item\Api\Document\Placeholder\ListResponse> */
	public function getLists(array $documentUids): array
	{
		$endpoints = [];
		foreach ($documentUids as $uid)
		{
			if (is_string($uid) && $uid !== '')
			{
				$endpoints[$uid] = "v1/document.placeholder.list/$uid/";
			}
		}
		if ($endpoints === [])
		{
			return [];
		}

		$result = $this->api->getBatch($endpoints);
		$results = $result->getData()['results'] ?? [];
		$responses = [];
		foreach ($endpoints as $uid => $endpoint)
		{
			$item = $results[$uid] ?? null;
			$response = new Item\Api\Document\Placeholder\ListResponse($item?->getData() ?? []);
			if ($item === null)
			{
				$response->addErrors($result->getErrors() ?: [new Main\Error('Placeholder response is missing')]);
			}
			else
			{
				$response->addErrors($item->getErrors());
			}
			$responses[$uid] = $response;
		}

		return $responses;
	}
}
