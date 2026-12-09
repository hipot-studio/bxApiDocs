<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\ProcessControl;

use Bitrix\Bizproc\Workflow\Template\UpdateByFilterTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\Type\DateTime;

/**
 * The limit of a handler of the node «Шаблон опубликован»: the starts of the handler by publications through REST
 * within the window begun at WINDOW_STARTED_AT. One row per handler started so at least once, overwritten by the
 * next window; a row of a deleted template is harmless and is not cleaned up.
 *
 * Fields:
 * <ul>
 * <li> HANDLER_TEMPLATE_ID int mandatory
 * <li> WINDOW_STARTED_AT datetime mandatory
 * <li> STARTS int mandatory default 0
 * </ul>
 */
class ProcessControlHandlerLimitTable extends DataManager
{
	use UpdateByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_process_control_handler_limit';
	}

	/**
	 * Adds the row of a handler unless the handler already has one. The statement is run directly and its own count
	 * is read at once: no event of the add can run a query in between.
	 *
	 * @return bool true - the row is added, false - the handler has a row already
	 */
	public static function insertIgnore(int $handlerTemplateId, DateTime $windowStartedAt, int $starts): bool
	{
		$connection = static::getEntity()->getConnection();
		$helper = $connection->getSqlHelper();
		$sql = $helper->getInsertIgnore(
			$helper->quote(static::getTableName()),
			' (' . $helper->quote('HANDLER_TEMPLATE_ID') . ', ' . $helper->quote('WINDOW_STARTED_AT') . ', '
				. $helper->quote('STARTS') . ')',
			' VALUES (' . $helper->convertToDbInteger($handlerTemplateId) . ', '
				. $helper->convertToDbDateTime($windowStartedAt) . ', '
				. $helper->convertToDbInteger($starts) . ')',
		);
		$connection->queryExecute($sql);

		return $connection->getAffectedRowsCount() > 0;
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('HANDLER_TEMPLATE_ID'))
				->configurePrimary(),
			(new DatetimeField('WINDOW_STARTED_AT'))
				->configureRequired(),
			(new IntegerField('STARTS'))
				->configureRequired()
				->configureDefaultValue(0),
		];
	}
}
