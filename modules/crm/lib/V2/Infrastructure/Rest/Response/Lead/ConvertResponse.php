<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Response\Lead;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\ConvertedEntity;
use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionResult;
use Bitrix\Rest\V3\Interaction\Response\Response;

/**
 * The answer of `crm.lead.convert`: the lead and every entity it ended up with, created or linked.
 *
 * The errors of the method list the entities in the same format, see {@see self::formatEntities()}.
 */
final class ConvertResponse extends Response
{
	/**
	 * @param list<array{entityTypeId: int, id: int, action: string, url: ?string}> $entities
	 */
	public function __construct(public int $leadId, public array $entities)
	{
	}

	/**
	 * @param callable(int $entityTypeId, int $id): ?string $urlBuilder
	 */
	public static function fromResult(LeadConversionResult $result, callable $urlBuilder): self
	{
		return new self($result->leadId, self::formatEntities($result->entities, $urlBuilder));
	}

	/**
	 * @param ConvertedEntity[] $entities
	 * @param callable(int $entityTypeId, int $id): ?string $urlBuilder
	 * @return list<array{entityTypeId: int, id: int, action: string, url: ?string}>
	 */
	public static function formatEntities(array $entities, callable $urlBuilder): array
	{
		$result = [];
		foreach ($entities as $entity)
		{
			$result[] = [
				'entityTypeId' => $entity->entityTypeId,
				'id' => $entity->id,
				'action' => $entity->action->value,
				'url' => $urlBuilder($entity->entityTypeId, $entity->id),
			];
		}

		return $result;
	}
}
