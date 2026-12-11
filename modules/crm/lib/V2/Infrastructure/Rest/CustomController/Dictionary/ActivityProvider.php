<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\CustomController\Dictionary;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Dictionary\ActivityProviderListRequestMapper;
use Bitrix\Crm\V2\Infrastructure\Rest\Exception\Dictionary\ActivityProviderNotFoundException;
use Bitrix\Crm\V2\Public\Provider\Dictionary\ActivityProviderDictionaryProvider;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Interaction\Request\GetRequest;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;

/**
 * `crm.dictionary.activityProvider.{get|list}` - the activity providers of the registry of the hit.
 *
 * The dictionary describes the providers rather than any activity of CRM, so no role of the CRM permissions
 * is checked here.
 *
 * The provider of the dictionary is created on every call and kept nowhere: it takes the shared registry when
 * it is created, and a controller keeping it would answer about the registry of its first call.
 *
 * There is no `#[DtoType]` here on purpose: the type comes from the `dtoFqcn` of the route. The attribute wins
 * over the route when the request is built, while `getDtoMapper()` keeps resolving the DTO of the route - the
 * type would end up with two sources instead of one.
 */
final class ActivityProvider extends RestController
{
	public function getAction(GetRequest $request): GetResponse
	{
		$entry = (new ActivityProviderDictionaryProvider())->getById($request->id, $this->getResponseLanguage());
		if ($entry === null)
		{
			throw new ActivityProviderNotFoundException($request->id);
		}

		return new GetResponse(
			$this->getDtoMapper()->mapOne($entry, $request->select?->getStructuredList() ?? []),
		);
	}

	public function listAction(ListRequest $request): ListResponse
	{
		$entries = (new ActivityProviderListRequestMapper())->map(
			(new ActivityProviderDictionaryProvider())->getList($this->getResponseLanguage()),
			$request,
		);

		return new ListResponse(
			$this->getDtoMapper()->mapCollection($entries, $request->select?->getStructuredList() ?? []),
		);
	}
}
