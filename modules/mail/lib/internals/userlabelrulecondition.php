<?php

namespace Bitrix\Mail\Internals;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\Entity;

class UserLabelRuleConditionTable extends DataManager
{
	use DeleteByFilterTrait;

	/**
	 * @return string
	 */
	public static function getTableName()
	{
		return 'b_mail_user_label_rule_cond';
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
			new Entity\IntegerField('RULE_ID', [
				'required' => true,
			]),
			new Entity\StringField('TYPE', [
				'required' => true,
			]),
			new Entity\StringField('VALUE', [
				'required' => true,
			]),
		];
	}
}
