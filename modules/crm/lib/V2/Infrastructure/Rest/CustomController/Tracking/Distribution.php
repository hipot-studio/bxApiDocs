<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\CustomController\Tracking;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Tracking\DistributionDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Tracking\SetDistributionRequest;
use Bitrix\Crm\V2\Internal\Entity\Tracking\CommunicationKind;
use Bitrix\Crm\V2\Internal\Entity\Tracking\SourceDistribution;
use Bitrix\Crm\V2\Internal\Service\Tracking\DistributionService;
use Bitrix\Crm\V2\Internal\Service\Tracking\TrackingAccess;
use Bitrix\Main\Request;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Structure\PaginationStructure;

/**
 * `crm.tracking.distribution.*`: the phone numbers and the emails of the pool the active sources hold - read for
 * every active source and written for several sources of one kind at once.
 *
 * No field of the distribution is filterable or sortable, so the framework refuses a filter and an order; the
 * sources come in the order of ID. A write passes the items to the distribution as given, which checks them after
 * the rights and the tariff of the call tracking, and answers the passed sources. Every action asks the rights
 * before it reads the input; the refusals reach the client through {@see TranslatesTrackingRefusals}.
 *
 * The end-to-end analytics has no public API yet, so the actions call `V2\Internal` directly, as {@see Trace}
 * does.
 */
#[DtoType(DistributionDto::class)]
final class Distribution extends RestController
{
	use TranslatesTrackingRefusals;

	public function __construct(
		?Request $request = null,
		private readonly TrackingAccess $access = new TrackingAccess(),
		private readonly DistributionService $service = new DistributionService(),
	)
	{
		parent::__construct($request);
	}

	/**
	 * Every active source with its numbers and emails, empty lists when it holds none.
	 */
	public function listAction(ListRequest $request): ListResponse
	{
		$userId = $this->getUserId();

		$distribution = $this->runTracking(0, function () use ($userId, $request): array {
			$this->access->assertCanRead($userId);
			$pagination = $request->pagination ?? PaginationStructure::create([]);

			return $this->service->list($userId, $pagination->getLimit(), $pagination->getOffset());
		});

		return new ListResponse(self::toCollection($distribution, $request->select?->getResponseKeys() ?? []));
	}

	/**
	 * The values of the kind of the passed sources, replaced; the other kind and the other sources stay. The answer
	 * is the passed sources in the order of the request, both kinds after the write.
	 */
	public function setAction(SetDistributionRequest $request): ListResponse
	{
		$userId = $this->getUserId();

		$distribution = $this->runTracking(0, function () use ($userId, $request): array {
			$this->access->assertCanModify($userId);

			return $this->service->set($userId, CommunicationKind::from($request->type), $request->items);
		});

		return new ListResponse(self::toCollection($distribution));
	}

	private function getUserId(): int
	{
		return (int)$this->getCurrentUser()?->getId();
	}

	/**
	 * @param list<SourceDistribution> $distribution
	 * @param string[] $select the fields to answer; empty answers every field
	 */
	private static function toCollection(array $distribution, array $select = []): DtoCollection
	{
		$items = new DtoCollection(DistributionDto::class);
		foreach ($distribution as $source)
		{
			$items->add(self::toDto($source, $select));
		}

		return $items;
	}

	/**
	 * @param string[] $select
	 */
	private static function toDto(SourceDistribution $source, array $select): DistributionDto
	{
		$dto = new DistributionDto();
		$dto->sourceId = $source->sourceId;
		$dto->phones = $source->phones;
		$dto->emails = $source->emails;
		if ($select === [])
		{
			return $dto;
		}

		$selected = new DistributionDto();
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
