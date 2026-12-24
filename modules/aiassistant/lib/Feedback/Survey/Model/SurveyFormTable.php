<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;

/**
 * One row per form handed to a user. The chat message carries a representation of the form, this
 * row carries its state: delivery and actual shows are kept apart, because a form that reached the
 * history is not yet a form the user saw.
 */
class SurveyFormTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_aiassistant_feedback_survey_form';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
				->configureSize(8),
			(new StringField('FORM_ID'))
				->configureRequired()
				->configureSize(64),
			(new IntegerField('USER_ID'))
				->configureRequired(),
			(new StringField('SURVEY_CODE'))
				->configureRequired()
				->configureSize(50),
			(new IntegerField('SURVEY_VERSION'))
				->configureRequired(),
			(new IntegerField('CHAT_ID'))
				->configureNullable(),
			(new IntegerField('MESSAGE_ID'))
				->configureSize(8)
				->configureNullable(),
			(new StringField('BLOCK_ID'))
				->configureSize(50)
				->configureNullable(),
			(new StringField('RUN_ID'))
				->configureSize(36)
				->configureNullable(),
			(new StringField('TRACE_ID'))
				->configureSize(32)
				->configureNullable(),
			(new StringField('STATE'))
				->configureRequired()
				->configureSize(20)
				->configureDefaultValue('active'),
			(new DatetimeField('DELIVERED_AT'))
				->configureNullable(),
			(new DatetimeField('FIRST_SHOWN_AT'))
				->configureNullable(),
			(new StringField('ANSWER_VALUE'))
				->configureSize(20)
				->configureNullable(),
			(new DatetimeField('ANSWER_SAVED_AT'))
				->configureNullable(),
			(new TextField('COMMENT'))
				->configureNullable(),
			(new DatetimeField('COMMENT_SAVED_AT'))
				->configureNullable(),
			(new StringField('PLATFORM'))
				->configureSize(20)
				->configureNullable(),
			(new StringField('SURFACE'))
				->configureSize(20)
				->configureNullable(),
			(new StringField('OS'))
				->configureSize(20)
				->configureNullable(),
		];
	}
}
