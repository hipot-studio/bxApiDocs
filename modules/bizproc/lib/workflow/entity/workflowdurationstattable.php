<?php

namespace Bitrix\Bizproc\Workflow\Entity;

use Bitrix\Bizproc\Workflow\Template\DeleteByFilterAndCountTrait;
use Bitrix\Main;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Event;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\ORM\Query\Query;

/**
 * Class WorkflowDurationStatTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowDurationStat_Query query()
 * @method static EO_WorkflowDurationStat_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowDurationStat_Result getById($id)
 * @method static EO_WorkflowDurationStat_Result getList(array $parameters = [])
 * @method static EO_WorkflowDurationStat_Entity getEntity()
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowDurationStat createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowDurationStat_Collection createCollection()
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowDurationStat wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowDurationStat_Collection wakeUpCollection($rows)
 */
class WorkflowDurationStatTable extends DataManager
{
	use DeleteByFilterAndCountTrait;

	private const DURATION_ROWS_LIMIT = 20;
	private const DURATION_TEMPLATE_BATCH_SIZE = 300;
	private const AVERAGE_DURATION_DEVIATION_PERCENT = 16;
	private const AVERAGE_DURATIONS_CACHE_TTL = 86400; // 60 * 60 * 24
	private const THREE_DAYS_IN_SECONDS = 259200; // 3600 * 24 *3

	private static array $cutDurationStatQueue = [];

	public static function getTableName()
	{
		return 'b_bp_workflow_duration_stat';
	}

	public static function getMap()
	{
		return [
			(new IntegerField('ID'))
				->configureAutocomplete(true)
				->configurePrimary(true)
			,
			(new StringField('WORKFLOW_ID'))
				->configureRequired(true)
				->configureSize(32)
				->addValidator(new LengthValidator(1, 32))
			,
			(new IntegerField('TEMPLATE_ID'))
				->configureRequired(true)
			,
			(new IntegerField('DURATION'))
				->configureRequired(true)
			,
		];
	}

	public static function getAverageDurationByTemplateId(int $templateId): ?int
	{
		$averageDuration = null;

		if ($templateId > 0)
		{
			$query =
				static::query()
					->setSelect(['ID', 'DURATION'])
					->where('TEMPLATE_ID', $templateId)
					->addOrder('ID', 'DESC')
					->setLimit(self::DURATION_ROWS_LIMIT)
					// ->setCacheTtl(static::AVERAGE_DURATIONS_CACHE_TTL)
			;
			$duration = $query->exec()->fetchCollection()->getDurationList();
			$averageDuration = self::calculateAverageDuration($duration);
		}

		return $averageDuration;
	}

	/**
	 * The average of every template by the same latest rows and the same formula as
	 * {@see self::getAverageDurationByTemplateId()}, read by a single query.
	 *
	 * @param int[] $templateIds
	 *
	 * @return array<int, int> template id => average duration, a template without rows is absent
	 */
	public static function getAverageDurationsByTemplateIds(array $templateIds): array
	{
		$templateIds = array_values(array_unique(array_filter(
			array_map('intval', $templateIds),
			static fn(int $templateId): bool => $templateId > 0,
		)));
		if (!$templateIds)
		{
			return [];
		}

		$durations = [];
		foreach (array_chunk($templateIds, self::DURATION_TEMPLATE_BATCH_SIZE) as $templateIdBatch)
		{
			$query = null;
			foreach ($templateIdBatch as $templateId)
			{
				$templateQuery = static::query()
					->setSelect(['TEMPLATE_ID', 'DURATION'])
					->where('TEMPLATE_ID', $templateId)
					->addOrder('ID', 'DESC')
					->setLimit(self::DURATION_ROWS_LIMIT)
				;
				if ($query === null)
				{
					$query = $templateQuery;
				}
				else
				{
					$query->unionAll($templateQuery);
				}
			}

			$rows = $query->exec();
			while ($row = $rows->fetch())
			{
				$templateId = (int)$row['TEMPLATE_ID'];
				$durations[$templateId][] = (int)$row['DURATION'];
			}
		}

		$averageDurations = [];
		foreach ($durations as $templateId => $templateDurations)
		{
			$averageDuration = self::calculateAverageDuration($templateDurations);
			if ($averageDuration !== null)
			{
				$averageDurations[$templateId] = $averageDuration;
			}
		}

		return $averageDurations;
	}

	/**
	 * The mean of the durations without the shortest and the longest of them.
	 *
	 * @param int[] $duration
	 */
	private static function calculateAverageDuration(array $duration): ?int
	{
		$total = count($duration);
		if ($total === 0)
		{
			return null;
		}

		$deviationCount = (int)(($total * self::AVERAGE_DURATION_DEVIATION_PERCENT) / 200);
		$length = $total - 2 * $deviationCount;

		$slicedDuration = $duration;
		if ($deviationCount !== 0)
		{
			sort($duration, SORT_NUMERIC);
			$slicedDuration = array_slice($duration, $deviationCount, $length);
		}

		return (int)(array_sum($slicedDuration) / $length);
	}

	public static function getWorkflowEfficiency(int $currentDuration, ?int $averageDuration): string
	{
		if (null === $averageDuration)
		{
			return 'first';
		}

		if ($currentDuration < $averageDuration)
		{
			return 'fast';
		}

		if ($currentDuration < ($averageDuration + self::THREE_DAYS_IN_SECONDS))
		{
			return 'slow';
		}

		return 'stopped';
	}

	public static function getOutdatedIds(int $templateId): array
	{
		$ids = [];
		if ($templateId > 0)
		{
			$query =
				static::query()
					->addSelect('ID')
					->where('TEMPLATE_ID', $templateId)
					->addOrder('ID', 'DESC')
					->setOffset(static::DURATION_ROWS_LIMIT)
					->setLimit(100)
			;
			$queryResult = $query->exec();
			$ids = $queryResult->fetchCollection()->getIdList();
		}

		return $ids;
	}

	public static function deleteAllByTemplateId(int $templateId)
	{
		static::deleteByFilterAndCount(Query::filter()->where('TEMPLATE_ID', $templateId));
	}

	public static function onAfterAdd(Event $event)
	{
		parent::onAfterAdd($event);

		$fields = $event->getParameter('fields');
		$templateId = $fields['TEMPLATE_ID'] ?? 0;

		self::$cutDurationStatQueue[$templateId] = true;
		static $isAddedBackgroundJod = false;
		if (!$isAddedBackgroundJod)
		{
			Main\Application::getInstance()->addBackgroundJob(
				[static::class, 'doBackgroundDurationStatCut'],
				[],
				Main\Application::JOB_PRIORITY_LOW - 10,
			);
			$isAddedBackgroundJod = true;
		}
	}

	public static function doBackgroundDurationStatCut()
	{
		$templateIds = array_keys(self::$cutDurationStatQueue);
		self::$cutDurationStatQueue = [];

		foreach ($templateIds as $templateId)
		{
			$ids = static::getOutdatedIds((int)$templateId);
			if ($ids)
			{
				static::deleteByFilterAndCount(Query::filter()->whereIn('ID', $ids));
			}
		}
	}

}
