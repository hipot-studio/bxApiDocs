<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage bitrix24
 * @copyright 2001-2017 Bitrix
 */

namespace Bitrix\Main\Mail;

use Bitrix\Main\Type;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\DB\SqlExpression;

class SenderSendCounter
{
	public const DEFAULT_LIMIT = 250;
	/**
	 * Returns the daily counter.
	 *
	 * @param string $email email for search current counter
	 * @return int
	 */
	public function get($email)
	{
		$counter = 0;
		$date = new Type\Date();

		$res = Internal\SenderSendCounterTable::getList(array(
			"filter" => array(
				"=DATE_STAT" => $date,
				"=EMAIL" => $email,
			)
		));

		if($cnt = $res->fetch())
		{
			$counter = $cnt["CNT"];
		}

		return $counter;
	}

	/**
	 * Returns the monthly counter.
	 *
	 * @param string $email email for search current counter
	 * @return int
	 */
	public function getMonthly($email)
	{
		$counter = 0;
		$date = new Type\Date(date("01.m.Y"), "d.m.Y");

		$res = Internal\SenderSendCounterTable::getList(array(
			"select" => array(
				new ExpressionField('CNT', 'SUM(CNT)'),
			),
			"filter" => array(
				">=DATE_STAT" => $date,
				"=EMAIL" => $email,
			)
		));

		if($cnt = $res->fetch())
		{
			$counter = $cnt["CNT"];
		}

		return $counter;
	}

	/**
	 * Returns the sum of the daily counters from the specified date up to today.
	 *
	 * @param string $email email for search current counter
	 * @param Type\Date $since first day to count
	 * @return int
	 */
	public function getSince(string $email, Type\Date $since): int
	{
		$res = Internal\SenderSendCounterTable::getList(array(
			"select" => array(
				new ExpressionField('CNT', 'SUM(CNT)'),
			),
			"filter" => array(
				">=DATE_STAT" => $since,
				"=EMAIL" => $email,
			)
		));

		$cnt = $res->fetch();

		return (int)($cnt["CNT"] ?? 0);
	}

	/**
	 * @param int $email
	 * @param int $increment
	 */
	public function increment($email, $increment = 1)
	{
		$insert = array(
			"DATE_STAT" => new Type\Date(),
			"EMAIL" => $email,
			"CNT" => $increment,
		);

		$entity = Internal\SenderSendCounterTable::getEntity();
		$updatedCounter = $entity->getConnection()->getType() === 'pgsql'
			? new SqlExpression('?#.?# + ?i', $entity->getDBTableName(), 'CNT', $increment)
			: new SqlExpression('?# + ?i', 'CNT', $increment)
		;

		Internal\SenderSendCounterTable::mergeData($insert, ['CNT' => $updatedCounter]);
	}
}
