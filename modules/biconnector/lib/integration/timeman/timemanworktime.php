<?php

namespace Bitrix\BIConnector\Integration\Timeman;

use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Main\Error;
use Bitrix\BIConnector\DataSource\Dataset;
use Bitrix\BIConnector\DataSource\DatasetFilter;
use Bitrix\BIConnector\DataSource\Field\DateTimeField;
use Bitrix\BIConnector\DataSource\Field\IntegerField;
use Bitrix\BIConnector\DataSource\Field\StringField;

class TimemanWorkTime extends Dataset
{
	protected const FIELD_NAME_PREFIX = 'TIMEMAN_WORKTIME_FIELD_';

	protected function getResultTableName(): string
	{
		return 'timeman_worktime';
	}

	public function getSqlTableAlias(): string
	{
		return 'TMWT';
	}

	protected function getConnectionTableName(): string
	{
		return 'b_timeman_entries';
	}

	protected function getTableDescription(): string
	{
		return $this->getMessage('TIMEMAN_WORKTIME_TABLE');
	}

	protected function getTableDescriptionFull(): string
	{
		return $this->getMessage('TIMEMAN_WORKTIME_TABLE_DESCRIPTION_FULL', '');
	}

	/**
	 * @return Result
	 */
	protected function onBeforeEvent(): Result
	{
		$result = parent::onBeforeEvent();

		if (!Loader::includeModule('timeman'))
		{
			$result->addError(new Error('Module is not installed'));
		}

		return $result;
	}

	/**
	 * Excludes unfinished workdays from the dataset.
	 *
	 * @return DatasetFilter
	 */
	protected function getFilter(): DatasetFilter
	{
		return new DatasetFilter(
			[
				'=CURRENT_STATUS' => 'CLOSED',
			],
			[
				new StringField('CURRENT_STATUS'),
			]
		);
	}

	protected function getFields(): array
	{
		$helper = $this->getSqlHelper();

		$workerJoin = $this->createJoin(
			"WORKER",
			"INNER JOIN b_user WORKER ON WORKER.ID = {$this->getAliasFieldName('USER_ID')}",
			"LEFT JOIN b_user WORKER ON WORKER.ID = {$this->getAliasFieldName('USER_ID')}",
		);

		return [
			(new IntegerField('WORKTIME_ID'))
				->setExpression($this->getAliasFieldName('ID'))
				->setPrimary(),
			(new IntegerField('WORKER_BY_ID'))
				->setExpression($this->getAliasFieldName('USER_ID')),
			(new StringField('WORKER_BY_FULL_NAME'))
				->setExpression("
					CASE WHEN {$this->getAliasFieldName('USER_ID')} > 0 THEN
						concat_ws(
							' ',
							nullif ({$workerJoin->getJoinFieldName('NAME')}, ''),
							nullif ({$workerJoin->getJoinFieldName('LAST_NAME')}, '')
						)
					ELSE NULL END
				")
				->setJoin($workerJoin),
			(new StringField('WORKER_BY'))
				->setExpression("
					CASE WHEN {$this->getAliasFieldName('USER_ID')} > 0 THEN 
						concat_ws( 
								' ', 
								{$helper->getConcatFunction("'['", $this->getAliasFieldName('USER_ID'), "']'")}, 
								nullif({$workerJoin->getJoinFieldName('NAME')}, ''), 
								nullif({$workerJoin->getJoinFieldName('LAST_NAME')}, '') 
						) 
					ELSE NULL END
				")
				->setJoin($workerJoin),
			(new DateTimeField('WORKTIME_START'))
				->setExpression($this->getAliasFieldName('DATE_START')),
			(new DateTimeField('WORKTIME_END'))
				->setExpression($this->getAliasFieldName('DATE_FINISH')),
			(new IntegerField('ACTIVE_TIME'))
				->setExpression($this->getAliasFieldName('DURATION'))
				->setMetric(),
			(new IntegerField('BREAK_TIME'))
				->setExpression($this->getAliasFieldName('TIME_LEAKS'))
				->setMetric(),
			(new IntegerField('WORKTIME_DURATION'))
				->setExpression("
					COALESCE({$this->getAliasFieldName('DURATION')}, 0)
					+ COALESCE({$this->getAliasFieldName('TIME_LEAKS')}, 0)
				")
				->setMetric(),
			(new IntegerField('START_COUNTER'))
				->setExpression("
					(
						SELECT COUNT(*)
						FROM b_timeman_work_time_event_log TMWTEL
						WHERE TMWTEL.WORKTIME_RECORD_ID = {$this->getAliasFieldName('ID')}
							AND TMWTEL.EVENT_TYPE IN ('START', 'START_WITH_ANOTHER_TIME')
					)
				")
				->setMetric(),
			(new IntegerField('BREAK_COUNTER'))
				->setExpression("
					(
						SELECT COUNT(*)
						FROM b_timeman_work_time_event_log TMWTEL
						WHERE TMWTEL.WORKTIME_RECORD_ID = {$this->getAliasFieldName('ID')}
							AND TMWTEL.EVENT_TYPE = 'PAUSE'
					)
				")
				->setMetric(),
			(new IntegerField('END_COUNTER'))
				->setExpression("
					(
						SELECT COUNT(*)
						FROM b_timeman_work_time_event_log TMWTEL
						WHERE TMWTEL.WORKTIME_RECORD_ID = {$this->getAliasFieldName('ID')}
							AND TMWTEL.EVENT_TYPE IN ('STOP', 'STOP_WITH_ANOTHER_TIME')
					)
				")
				->setMetric(),
		];
	}
}
