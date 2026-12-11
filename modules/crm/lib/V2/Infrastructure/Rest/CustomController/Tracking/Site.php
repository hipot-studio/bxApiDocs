<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\CustomController\Tracking;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Tracking\SiteDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Tracking\TrackingGetRequest;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Tracking\TrackingIdRequest;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Tracking\TrackingUpdateRequest;
use Bitrix\Crm\V2\Internal\Entity;
use Bitrix\Crm\V2\Internal\Service\Tracking\SiteService;
use Bitrix\Crm\V2\Internal\Service\Tracking\TrackingAccess;
use Bitrix\Main\Request;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\RequiredGroup;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Request\AddRequest;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Structure\PaginationStructure;

/**
 * `crm.tracking.site.*`: the external sites the call tracker of the end-to-end analytics serves - read, added,
 * changed and deleted one by one.
 *
 * No field of a site is filterable or sortable, so the framework refuses a filter and an order; the sites come in
 * the order of ID. An add and an update answer the written site. Every action asks the rights before it reads the
 * fields of the input; only what the request checks while it is made comes earlier - the format of `id` and a
 * `filter` sent to a method by ID - and it tells nothing of the site. The refusals reach the client through
 * {@see TranslatesTrackingRefusals}.
 *
 * The end-to-end analytics has no public API yet, so the actions call `V2\Internal` directly, as {@see Trace}
 * does.
 */
#[DtoType(SiteDto::class)]
final class Site extends RestController
{
	use TranslatesTrackingRefusals;

	/** The writable fields of the DTO and the changes of the service they stand for. */
	private const CHANGES_OF_FIELDS = [
		'address' => SiteService::CHANGE_ADDRESS,
		'isActive' => SiteService::CHANGE_IS_ACTIVE,
		'phones' => SiteService::CHANGE_PHONES,
		'emails' => SiteService::CHANGE_EMAILS,
		'replaceText' => SiteService::CHANGE_REPLACE_TEXT,
		'enrichText' => SiteService::CHANGE_ENRICH_TEXT,
		'resolveDuplicates' => SiteService::CHANGE_RESOLVE_DUPLICATES,
	];

	public function __construct(
		?Request $request = null,
		private readonly TrackingAccess $access = new TrackingAccess(),
		private readonly SiteService $service = new SiteService(),
	)
	{
		parent::__construct($request);
	}

	/**
	 * Every site, active or not.
	 */
	public function listAction(ListRequest $request): ListResponse
	{
		$userId = $this->getUserId();

		$sites = $this->runTracking(0, function () use ($userId, $request): array {
			$this->access->assertCanRead($userId);
			$pagination = $request->pagination ?? PaginationStructure::create([]);

			return $this->service->list($userId, $pagination->getLimit(), $pagination->getOffset());
		});

		$select = $request->select?->getResponseKeys() ?? [];
		$items = new DtoCollection(SiteDto::class);
		foreach ($sites as $site)
		{
			$items->add($this->toDto($site, $select));
		}

		return new ListResponse($items);
	}

	public function getAction(TrackingGetRequest $request): GetResponse
	{
		$userId = $this->getUserId();

		$site = $this->runTracking(0, function () use ($userId, $request): Entity\Tracking\TrackingSite {
			$this->access->assertCanRead($userId);

			return $this->service->get($userId, $request->id);
		});

		return new GetResponse($this->toDto($site, $request->select?->getResponseKeys() ?? []));
	}

	/**
	 * A new site; what is not passed gets the values the form of the editor offers. The answer is the site.
	 */
	public function addAction(AddRequest $request): GetResponse
	{
		$userId = $this->getUserId();

		$site = $this->runTracking(0, function () use ($userId, $request): Entity\Tracking\TrackingSite {
			$this->access->assertCanModify($userId);
			/** @var SiteDto $dto */
			$dto = $request->fields->convertToDto(RequiredGroup::Add->value);

			return $this->service->add($userId, self::changesOf($dto));
		});

		return new GetResponse($this->toDto($site));
	}

	/**
	 * The passed fields of the site; the rest is kept. The answer is the site, an unchanged one included.
	 */
	public function updateAction(TrackingUpdateRequest $request): GetResponse
	{
		$userId = $this->getUserId();

		$site = $this->runTracking(0, function () use ($userId, $request): Entity\Tracking\TrackingSite {
			$this->access->assertCanModify($userId);
			/** @var SiteDto $dto */
			$dto = $request->fields->convertToDto(RequiredGroup::Update->value);

			return $this->service->update($userId, $request->id, self::changesOf($dto));
		});

		return new GetResponse($this->toDto($site));
	}

	public function deleteAction(TrackingIdRequest $request): DeleteResponse
	{
		$userId = $this->getUserId();

		$this->runTracking(0, function () use ($userId, $request): void {
			$this->access->assertCanModify($userId);

			$this->service->delete($userId, $request->id);
		});

		return new DeleteResponse();
	}

	private function getUserId(): int
	{
		return (int)$this->getCurrentUser()?->getId();
	}

	/**
	 * @return array<string, mixed> the fields passed in the input, already checked against the DTO, as the
	 * changes of the service
	 */
	private static function changesOf(SiteDto $dto): array
	{
		$changes = [];
		foreach (self::CHANGES_OF_FIELDS as $field => $change)
		{
			if (isset($dto->{$field}))
			{
				$changes[$change] = $dto->{$field};
			}
		}

		return $changes;
	}

	/**
	 * @param string[] $select the fields to answer; empty answers every field
	 */
	private function toDto(Entity\Tracking\TrackingSite $site, array $select = []): SiteDto
	{
		$dto = new SiteDto();
		$dto->id = $site->id;
		$dto->host = $site->host;
		$dto->address = $site->address;
		$dto->isActive = $site->isActive;
		$dto->isInstalled = $site->isInstalled;
		$dto->phones = $site->phones;
		$dto->emails = $site->emails;
		$dto->replaceText = $site->replaceText;
		$dto->enrichText = $site->enrichText;
		$dto->resolveDuplicates = $site->resolveDuplicates;
		if ($select === [])
		{
			return $dto;
		}

		$selected = new SiteDto();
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
