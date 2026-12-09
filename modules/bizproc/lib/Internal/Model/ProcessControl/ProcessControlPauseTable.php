<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\ProcessControl;

use Bitrix\Bizproc\Workflow\Template\UpdateByFilterTrait;
use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddMergeTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\Type\DateTime;

/**
 * The pause of a pair (handler, source) of the node «Шаблон опубликован»: a start of the handler by a publication
 * of the source pauses the pair until PAUSED_UNTIL. One row per pair, overwritten by the next start; a row of a
 * deleted template is harmless and is not cleaned up.
 *
 * Fields:
 * <ul>
 * <li> HANDLER_TEMPLATE_ID int mandatory
 * <li> SOURCE_TEMPLATE_ID int mandatory
 * <li> PAUSED_UNTIL datetime mandatory
 * </ul>
 */
class ProcessControlPauseTable extends DataManager
{
	use AddMergeTrait;
	use UpdateByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_process_control_pause';
	}

	/**
	 * Adds the row of a pair unless the pair already has one. The statement is run directly and its own count is
	 * read at once: no event of the add can run a query in between.
	 *
	 * @return bool true - the row is added, false - the pair has a row already
	 */
	public static function insertIgnore(int $handlerTemplateId, int $sourceTemplateId, DateTime $pausedUntil): bool
	{
		$connection = static::getEntity()->getConnection();
		$helper = $connection->getSqlHelper();
		$sql = $helper->getInsertIgnore(
			$helper->quote(static::getTableName()),
			' (' . $helper->quote('HANDLER_TEMPLATE_ID') . ', ' . $helper->quote('SOURCE_TEMPLATE_ID') . ', '
				. $helper->quote('PAUSED_UNTIL') . ')',
			' VALUES (' . $helper->convertToDbInteger($handlerTemplateId) . ', '
				. $helper->convertToDbInteger($sourceTemplateId) . ', '
				. $helper->convertToDbDateTime($pausedUntil) . ')',
		);
		$connection->queryExecute($sql);

		return $connection->getAffectedRowsCount() > 0;
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('HANDLER_TEMPLATE_ID'))
				->configurePrimary(),
			(new IntegerField('SOURCE_TEMPLATE_ID'))
				->configurePrimary(),
			(new DatetimeField('PAUSED_UNTIL'))
				->configureRequired(),
		];
	}
}
