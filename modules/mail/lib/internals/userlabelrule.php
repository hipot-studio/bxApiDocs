<?php

namespace Bitrix\Mail\Internals;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\Entity;

class UserLabelRuleTable extends DataManager
{
	use DeleteByFilterTrait;

	/**
	 * @return string
	 */
	public static function getTableName()
	{
		return 'b_mail_user_label_rule';
	}

	/**
	 * @return array
	 */
	public static function getMap()
	{
		return [
			new Entity\IntegerField('ID', [
				'primary' => true,
				'autocomplete' => true,
			]),
			new Entity\IntegerField('LABEL_ID', [
				'required' => true,
			]),
			new Entity\IntegerField('SORT', [
				'default_value' => 100,
			]),
			new Entity\DatetimeField('DATE_INSERT', [
				'required' => true,
			]),
			new Entity\IntegerField('GENERATION', [
				'default_value' => 0,
			]),
		];
	}
}
