<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\Params\DebugTrace;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\Provider\Params\FilterInterface;

class DebugTraceFilter implements FilterInterface
{
	private array $filter;

	public function __construct(array $filter = [])
	{
		$this->filter = $filter;
	}

	/**
	 * @throws ArgumentException
	 */
	public function prepareFilter(): ConditionTree
	{
		$result = new ConditionTree();

		if (isset($this->filter['DEBUG_SESSION_ID']))
		{
			$result->where('DEBUG_SESSION_ID', '=', (int)$this->filter['DEBUG_SESSION_ID']);
		}

		if (isset($this->filter['>ID']))
		{
			$result->where('ID', '>', (int)$this->filter['>ID']);
		}

		if (is_array($this->filter['SOURCES'] ?? null) && $this->filter['SOURCES'] !== [])
		{
			$result->where($this->prepareSources($this->filter['SOURCES']));
		}

		return $result;
	}

	/**
	 * A row of one of the sources: by type alone (null instead of the keys) or by type and one of its keys.
	 *
	 * @param array<string, string[]|null> $sources
	 */
	private function prepareSources(array $sources): ConditionTree
	{
		$condition = (new ConditionTree())->logic(ConditionTree::LOGIC_OR);
		foreach ($sources as $type => $keys)
		{
			$source = (new ConditionTree())->where('TYPE', '=', (string)$type);
			if (is_array($keys))
			{
				$source->whereIn('KEY', $keys);
			}

			$condition->where($source);
		}

		return $condition;
	}
}
