<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\Tracking;

use Bitrix\Crm\Tracking\Internals\SourceFieldTable;
use Bitrix\Crm\Tracking\Internals\SourceTable;
use Bitrix\Crm\V2\Internal\Entity\Tracking\CommunicationKind;
use Bitrix\Crm\V2\Internal\Entity\Tracking\SourceDistribution;
use Bitrix\Crm\V2\Internal\Entity\Tracking\SourceRecord;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;

/**
 * Reads the distribution of the numbers and the emails of the pool over the active sources from the tables
 * themselves: only an active source takes part in it, the values an archived one keeps are not distributed.
 *
 * Nothing is cached, so what the screen of the pool or legacy wrote is seen at once.
 *
 * @internal
 */
final class DistributionRepository
{
	private const ACTIVE_SOURCE = 'ACTIVE_SOURCE';

	public function __construct(
		private readonly SourceRepository $sources = new SourceRepository(),
	)
	{
	}

	/**
	 * @return list<SourceDistribution> a page of the active records of the sources, by ID, each with its numbers
	 * and emails, empty when it holds none
	 */
	public function listActive(int $limit, int $offset): array
	{
		$records = $this->sources->withFields($this->sources->listPageWithoutFields(true, [], $limit, $offset));

		return array_map(
			static fn(SourceRecord $record): SourceDistribution => new SourceDistribution(
				$record->id,
				$record->fields[CommunicationKind::Phone->fieldCode()] ?? [],
				$record->fields[CommunicationKind::Email->fieldCode()] ?? [],
			),
			$records,
		);
	}

	/**
	 * Reads with one query the values of the kind joined to their active sources.
	 *
	 * @return array<int, list<string>> the ID of an active source => its values of the kind in the order stored;
	 * a source without them is absent
	 */
	public function activeValues(CommunicationKind $kind): array
	{
		$rows =
			SourceFieldTable::query()
				->setSelect(['SOURCE_ID', 'VALUE'])
				->registerRuntimeField(
					new Reference(
						self::ACTIVE_SOURCE,
						SourceTable::class,
						Join::on('this.SOURCE_ID', 'ref.ID'),
						['join_type' => Join::TYPE_INNER],
					),
				)
				->where('CODE', $kind->fieldCode())
				->where(self::ACTIVE_SOURCE . '.ACTIVE', 'Y')
				->setOrder(['SOURCE_ID' => 'ASC', 'ID' => 'ASC'])
				->exec()
		;

		$values = [];
		while ($row = $rows->fetch())
		{
			$values[(int)$row['SOURCE_ID']][] = (string)$row['VALUE'];
		}

		return $values;
	}
}
