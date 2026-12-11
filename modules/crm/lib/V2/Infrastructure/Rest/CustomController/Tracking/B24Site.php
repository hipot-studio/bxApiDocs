<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\CustomController\Tracking;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Tracking\B24SiteDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Tracking\TrackingUpdateRequest;
use Bitrix\Crm\V2\Internal\Entity;
use Bitrix\Crm\V2\Internal\Service\Tracking\B24SiteService;
use Bitrix\Crm\V2\Internal\Service\Tracking\TrackingAccess;
use Bitrix\Main\Request;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\RequiredGroup;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Structure\PaginationStructure;

/**
 * `crm.tracking.b24site.*`: the sites and the stores of Bitrix24 the current user reads in landing, and their
 * exclusion from the call tracker, changed site by site.
 *
 * No field of a site is filterable or sortable, so the framework refuses a filter and an order; the sites come in
 * the order of ID. Every action asks the rights before it reads the input; the refusals reach the client through
 * {@see TranslatesTrackingRefusals}.
 *
 * The end-to-end analytics has no public API yet, so the actions call `V2\Internal` directly, as {@see Trace}
 * does.
 */
#[DtoType(B24SiteDto::class)]
final class B24Site extends RestController
{
	use TranslatesTrackingRefusals;

	public function __construct(
		?Request $request = null,
		private readonly TrackingAccess $access = new TrackingAccess(),
		private readonly B24SiteService $service = new B24SiteService(),
	)
	{
		parent::__construct($request);
	}

	public function listAction(ListRequest $request): ListResponse
	{
		$userId = $this->getUserId();

		$sites = $this->runTracking(0, function () use ($userId, $request): array {
			$this->access->assertCanRead($userId);
			$pagination = $request->pagination ?? PaginationStructure::create([]);

			return $this->service->list($userId, $pagination->getLimit(), $pagination->getOffset());
		});

		$select = $request->select?->getResponseKeys() ?? [];
		$items = new DtoCollection(B24SiteDto::class);
		foreach ($sites as $site)
		{
			$items->add($this->toDto($site, $select));
		}

		return new ListResponse($items);
	}

	/**
	 * Excludes the site from the call tracker or takes the exclusion off; the answer is the site. A site out of
	 * the list of the user is "not found".
	 */
	public function updateAction(TrackingUpdateRequest $request): GetResponse
	{
		$userId = $this->getUserId();

		$site = $this->runTracking(0, function () use ($userId, $request): Entity\Tracking\B24Site {
			$this->access->assertCanModify($userId);
			/** @var B24SiteDto $dto */
			$dto = $request->fields->convertToDto(RequiredGroup::Update->value);

			return $this->service->setExcluded($userId, $request->id, $dto->isExcluded);
		});

		return new GetResponse($this->toDto($site));
	}

	private function getUserId(): int
	{
		return (int)$this->getCurrentUser()?->getId();
	}

	/**
	 * @param string[] $select the fields to answer; empty answers every field
	 */
	private function toDto(Entity\Tracking\B24Site $site, array $select = []): B24SiteDto
	{
		$dto = new B24SiteDto();
		$dto->id = $site->id;
		$dto->title = $site->title;
		$dto->domain = $site->domain;
		$dto->type = $site->type;
		$dto->channelCode = $site->channelCode->value;
		$dto->isExcluded = $site->isExcluded;
		if ($select === [])
		{
			return $dto;
		}

		$selected = new B24SiteDto();
		$fields = $dto->getFields();
		foreach ($select as $field)
		{
			if (isset($fields[$field]))
			{
				$selected->{$field} = $dto->{$field};
			}
		}

		return $selected;
	}
}
