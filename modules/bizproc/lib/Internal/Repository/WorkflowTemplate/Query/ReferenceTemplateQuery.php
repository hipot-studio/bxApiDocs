<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\Query;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;

/**
 * The only rule of choosing the reference (system) template of a SYSTEM_CODE: a Nodes template with this code,
 * and among duplicates of the code the one with the lowest ID. Every lookup asks for the order of ID ascending
 * explicitly, so the choice never depends on the order in which the database hands the rows out.
 */
final class ReferenceTemplateQuery
{
	/**
	 * Narrows $query to the reference candidates of $systemCode, lowest ID first. The caller adds its select and
	 * setLimit(1) to take the reference itself.
	 */
	public static function applyTo(Query $query, string $systemCode): Query
	{
		return $query
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->where('SYSTEM_CODE', $systemCode)
			->setOrder(['ID' => 'ASC'])
		;
	}

	/**
	 * The reference of every code found, by a single query. Codes without a reference are absent from the result.
	 *
	 * @param list<string> $systemCodes
	 * @return array<string, array{ID: int, MODIFIED: ?DateTime}>
	 */
	public static function findFirstByCodes(array $systemCodes): array
	{
		$systemCodes = array_values(array_unique(array_filter(
			$systemCodes,
			static fn($code): bool => is_string($code) && $code !== '',
		)));
		if ($systemCodes === [])
		{
			return [];
		}

		$rows = WorkflowTemplateTable::query()
			->setSelect(['ID', 'SYSTEM_CODE', 'MODIFIED'])
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->whereIn('SYSTEM_CODE', $systemCodes)
			->setOrder(['ID' => 'ASC'])
			->exec()
		;

		$references = [];
		while ($row = $rows->fetch())
		{
			$code = (string)$row['SYSTEM_CODE'];
			if (isset($references[$code]))
			{
				continue;
			}

			$references[$code] = [
				'ID' => (int)$row['ID'],
				'MODIFIED' => $row['MODIFIED'] instanceof DateTime ? $row['MODIFIED'] : null,
			];
		}

		return $references;
	}
}
