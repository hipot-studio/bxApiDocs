<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Label;

use Bitrix\Mail\Internals\UserLabelRuleGenerationTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;

/**
 * The generation of the auto-label rules of the portal and the number of rules that exist, kept in
 * one row. Every write of the rules advances the generation in its own transaction, so the order of
 * generations is the order of commits: a rule committed after a message arrived always carries a
 * generation above the one the arrival saw.
 *
 * No row reads as an empty portal; the first write of a rule creates it.
 */
class RuleGenerationCounter
{
	/**
	 * A plain read: it neither waits for a write of the rules nor holds anything.
	 *
	 * @return array{generation: int, ruleCount: int}
	 */
	public function read(): array
	{
		$row = UserLabelRuleGenerationTable::getRow([
			'select' => ['GENERATION', 'RULE_COUNT'],
			'filter' => ['=ID' => UserLabelRuleGenerationTable::ROW_ID],
		]);

		return [
			'generation' => (int)($row['GENERATION'] ?? 0),
			'ruleCount' => (int)($row['RULE_COUNT'] ?? 0),
		];
	}

	/**
	 * Called inside the transaction that writes the rules, after every other lock it takes: the row
	 * stays locked until that transaction ends, and writes of the rules queue up on it.
	 *
	 * @param int $ruleCountDelta Rules actually inserted (positive) or deleted (negative).
	 * @return int The new generation.
	 */
	public function advance(int $ruleCountDelta): int
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$tableName = UserLabelRuleGenerationTable::getTableName();
		// The stored values are qualified by the table: a bare name is ambiguous with EXCLUDED on PostgreSQL.
		$storedGeneration = $sqlHelper->quote($tableName) . '.' . $sqlHelper->quote('GENERATION');
		$storedRuleCount = $sqlHelper->quote($tableName) . '.' . $sqlHelper->quote('RULE_COUNT');

		[$sql] = $sqlHelper->prepareMerge(
			$tableName,
			['ID'],
			[
				'ID' => UserLabelRuleGenerationTable::ROW_ID,
				'GENERATION' => 1,
				'RULE_COUNT' => max(0, $ruleCountDelta),
			],
			[
				'GENERATION' => new SqlExpression($storedGeneration . ' + 1'),
				'RULE_COUNT' => new SqlExpression(
					'CASE WHEN ' . $storedRuleCount . ' + (?i) > 0 THEN ' . $storedRuleCount . ' + (?i) ELSE 0 END',
					$ruleCountDelta,
					$ruleCountDelta,
				),
			],
		);
		$connection->queryExecute($sql);

		return $this->read()['generation'];
	}
}
