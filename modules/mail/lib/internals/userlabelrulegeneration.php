<?php

namespace Bitrix\Mail\Internals;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\Entity;

/**
 * Generation counter of the user label rules: one row per portal, under ROW_ID.
 */
class UserLabelRuleGenerationTable extends DataManager
{
	public const ROW_ID = 1;

	/**
	 * @return string
	 */
	public static function getTableName()
	{
		return 'b_mail_user_label_rule_gen';
	}

	/**
	 * @return array
	 */
	public static function getMap()
	{
		return [
			new Entity\IntegerField('ID', [
				'primary' => true,
			]),
			new Entity\IntegerField('GENERATION', [
				'default_value' => 0,
			]),
			new Entity\IntegerField('RULE_COUNT', [
				'default_value' => 0,
			]),
		];
	}
}
