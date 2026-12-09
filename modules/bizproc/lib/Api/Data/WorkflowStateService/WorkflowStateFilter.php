<?php

namespace Bitrix\Bizproc\Api\Data\WorkflowStateService;

use Bitrix\Bizproc\Workflow\Entity\WorkflowUserTable;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;

class WorkflowStateFilter
{
	public const PRESET_IN_WORK = 'in_work';
	public const PRESET_STARTED = 'started';
	public const PRESET_HAS_TASK = 'has_task';
	public const PRESET_ALL_COMPLETED = 'all_completed';
	public const PRESET_ACTIVE_TASK = 'active_task';
	public const PRESET_COMMENT = 'comment';
	public const PRESET_FORGOTTEN = 'forgotten';
	public const PRESET_DEFAULT = self::PRESET_IN_WORK;

	public const FORGOTTEN_PERIOD_DAYS = 180;

	private const SECONDS_IN_DAY = 86400;

	public static function getPresetList(): array
	{
		return [
			[
				'id' => static::PRESET_IN_WORK,
				'name' => Loc::getMessage('BIZPROC_API_DATA_WORKFLOW_STATE_FILTER_PRESET_IN_WORK'),
				'default' => true,
			],
			[
				'id' => static::PRESET_STARTED,
				'name' => Loc::getMessage('BIZPROC_API_DATA_WORKFLOW_STATE_FILTER_PRESET_STARTED'),
			],
			[
				'id' => static::PRESET_HAS_TASK,
				'name' => Loc::getMessage('BIZPROC_API_DATA_WORKFLOW_STATE_FILTER_PRESET_HAS_TASK_MSGVER_1'),
			],
			[
				'id' => static::PRESET_ALL_COMPLETED,
				'name' => Loc::getMessage('BIZPROC_API_DATA_WORKFLOW_STATE_FILTER_PRESET_ALL_COMPLETED'),
			],
			[
				'id' => static::PRESET_ACTIVE_TASK,
				'name' => Loc::getMessage('BIZPROC_API_DATA_WORKFLOW_STATE_FILTER_PRESET_ACTIVE_TASK'),
			],
			[
				'id' => static::PRESET_COMMENT,
				'name' => Loc::getMessage('BIZPROC_API_DATA_WORKFLOW_STATE_FILTER_PRESET_COMMENT'),
			],
			[
				'id' => static::PRESET_FORGOTTEN,
				'name' => Loc::getMessage('BIZPROC_API_DATA_WORKFLOW_STATE_FILTER_PRESET_FORGOTTEN'),
			],
		];
	}

	public static function getForgottenThreshold(): DateTime
	{
		return DateTime::createFromTimestamp(time() - static::FORGOTTEN_PERIOD_DAYS * static::SECONDS_IN_DAY);
	}

	public static function getForgottenOrmFilter(): array
	{
		return [
			'=IS_AUTHOR' => 1,
			'=WORKFLOW_STATUS' => WorkflowUserTable::WORKFLOW_STATUS_ACTIVE,
			'<=MODIFIED' => static::getForgottenThreshold(),
		];
	}

	public static function isDefined(string $presetId): bool
	{
		return in_array($presetId, array_column(static::getPresetList(), 'id'), true);
	}
}
