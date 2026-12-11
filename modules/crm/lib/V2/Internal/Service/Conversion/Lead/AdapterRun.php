<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Conversion\Lead;

/**
 * One pass of the legacy converter: what it reported and where it stopped.
 *
 * @internal
 */
final class AdapterRun
{
	/** The order the converter creates the targets in. */
	private const ENTITY_ORDER = [
		\CCrmOwnerType::Company,
		\CCrmOwnerType::Contact,
		\CCrmOwnerType::Deal,
	];

	/**
	 * @param int|null $failedEntityTypeId the target whose phase threw, or the lead for its own phases
	 * @param string|null $productRowsError set when the deal is created but its product rows are not saved
	 */
	public function __construct(
		public readonly array $resultData,
		public readonly ?\Throwable $error,
		public readonly ?int $failedEntityTypeId = null,
		public readonly ?string $productRowsError = null,
	)
	{
	}

	/**
	 * @return ConvertedEntity[] created or linked by the run, in the order the converter processes them
	 */
	public function getEntities(): array
	{
		$result = [];
		foreach (self::ENTITY_ORDER as $entityTypeId)
		{
			$entityTypeName = \CCrmOwnerType::ResolveName($entityTypeId);
			$id = (int)($this->resultData[$entityTypeName] ?? 0);
			if ($id <= 0)
			{
				continue;
			}

			$action = empty($this->resultData['IS_RECENT_' . $entityTypeName])
				? ConversionAction::Linked
				: ConversionAction::Created
			;
			$result[] = new ConvertedEntity($entityTypeId, $id, $action);
		}

		return $result;
	}
}
