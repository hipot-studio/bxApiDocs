<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

class ReplicateParamsDto extends Dto
{
	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_PERIOD_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_PERIOD_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $period;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_EVERY_DAY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_EVERY_DAY_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $everyDay;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_WORKDAY_ONLY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_WORKDAY_ONLY_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $workdayOnly;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_DAILY_MONTH_INTERVAL_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_DAILY_MONTH_INTERVAL_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $dailyMonthInterval;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_EVERY_WEEK_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_EVERY_WEEK_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $everyWeek;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_MONTHLY_TYPE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_MONTHLY_TYPE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $monthlyType;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_MONTHLY_DAY_NUM_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_MONTHLY_DAY_NUM_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $monthlyDayNum;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_MONTHLY_MONTH_NUM_1_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_MONTHLY_MONTH_NUM_1_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $monthlyMonthNum1;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_MONTHLY_WEEK_DAY_NUM_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_MONTHLY_WEEK_DAY_NUM_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $monthlyWeekDayNum;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_MONTHLY_WEEK_DAY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_MONTHLY_WEEK_DAY_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $monthlyWeekDay;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_MONTHLY_MONTH_NUM_2_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_MONTHLY_MONTH_NUM_2_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $monthlyMonthNum2;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_YEARLY_TYPE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_YEARLY_TYPE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $yearlyType;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_YEARLY_DAY_NUM_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_YEARLY_DAY_NUM_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $yearlyDayNum;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_YEARLY_MONTH_1_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_YEARLY_MONTH_1_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $yearlyMonth1;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_YEARLY_WEEK_DAY_NUM_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_YEARLY_WEEK_DAY_NUM_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $yearlyWeekDayNum;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_YEARLY_WEEK_DAY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_YEARLY_WEEK_DAY_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $yearlyWeekDay;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_YEARLY_MONTH_2_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_YEARLY_MONTH_2_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $yearlyMonth2;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_TIME_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_TIME_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $time;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_TIMEZONE_OFFSET_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_TIMEZONE_OFFSET_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $timezoneOffset;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_START_DATE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_START_DATE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $startDate;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_REPEAT_TILL_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_REPEAT_TILL_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $repeatTill;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_END_DATE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_END_DATE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $endDate;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_TIMES_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_TIMES_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $times;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_WEEK_DAYS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_WEEK_DAYS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?array $weekDays;

	#[Editable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_DEADLINE_OFFSET_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_DEADLINE_OFFSET_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $deadlineOffset;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_NEXT_EXECUTION_TIME_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_DTO_TEMPLATE_REPLICATE_PARAMS_NEXT_EXECUTION_TIME_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $nextExecutionTime;
}
