<?php

namespace Bitrix\Crm\AutomatedSolution\Entity;

use Bitrix\Crm\Model\Dynamic\TypeTable;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;

/**
 * Additional bindings of a smart process type to automated solutions (workplaces).
 * The primary binding is still stored in the type itself (CUSTOM_SECTION_ID).
 */
final class AutomatedSolutionAdditionalTypeTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_crm_automated_solution_additional_type';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,

			(new IntegerField('AUTOMATED_SOLUTION_ID'))
				->configureRequired()
			,

			(new IntegerField('TYPE_ID'))
				->configureRequired()
			,

			(new IntegerField('SORT'))
				->configureRequired()
				->configureDefaultValue(0)
			,

			(new Reference(
				'AUTOMATED_SOLUTION',
				AutomatedSolutionTable::class,
				Join::on('this.AUTOMATED_SOLUTION_ID', 'ref.ID'),
			))
				->configureJoinType(Join::TYPE_INNER)
			,

			(new Reference(
				'TYPE',
				TypeTable::class,
				Join::on('this.TYPE_ID', 'ref.ID'),
			))
				->configureJoinType(Join::TYPE_INNER)
			,
		];
	}

	public static function deleteByTypeId(int $typeId): void
	{
		self::deleteByFilter(['=TYPE_ID' => $typeId]);
	}

	public static function deleteByAutomatedSolutionId(int $automatedSolutionId): void
	{
		self::deleteByFilter(['=AUTOMATED_SOLUTION_ID' => $automatedSolutionId]);
	}

	private static function deleteByFilter(array $filter): void
	{
		$rows = self::getList([
			'select' => ['ID'],
			'filter' => $filter,
		]);

		while ($row = $rows->fetch())
		{
			self::delete((int)$row['ID']);
		}
	}
}
