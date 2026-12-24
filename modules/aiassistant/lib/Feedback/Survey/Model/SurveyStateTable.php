<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Per-user state of one survey version: whether the user has earned the survey, how many times it
 * was offered and what was answered. A user has one row per survey version, so the version key is
 * part of the primary key: changing the version starts the accounting over by design.
 */
class SurveyStateTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_feedback_survey_state';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('USER_ID'))
				->configurePrimary(),
			(new StringField('SURVEY_CODE'))
				->configurePrimary()
				->configureSize(50),
			(new IntegerField('SURVEY_VERSION'))
				->configurePrimary(),
			(new IntegerField('SAMPLE_BUCKET'))
				->configureRequired()
				->configureDefaultValue(0),
			(new IntegerField('SUCCESS_RUN_COUNT'))
				->configureRequired()
				->configureDefaultValue(0),
			// The run the counter last grew on, so a repeated callback of the same run is ignored.
			(new StringField('LAST_RUN_ID'))
				->configureSize(36)
				->configureNullable(),
			// The last runs the counter grew on, newest first, comma separated: a callback repeated
			// after another run of the same user is still a repeat and must not count again.
			(new StringField('RECENT_RUN_IDS'))
				->configureSize(255)
				->configureNullable(),
			(new IntegerField('ATTEMPT_COUNT'))
				->configureRequired()
				->configureDefaultValue(0),
			(new DatetimeField('LAST_SHOWN_AT'))
				->configureNullable(),
			(new DatetimeField('NEXT_ALLOWED_AT'))
				->configureNullable(),
			(new StringField('ANSWER_VALUE'))
				->configureSize(20)
				->configureNullable(),
			(new DatetimeField('ANSWER_SAVED_AT'))
				->configureNullable(),
			(new DatetimeField('COMPLETED_AT'))
				->configureNullable(),
		];
	}
}
