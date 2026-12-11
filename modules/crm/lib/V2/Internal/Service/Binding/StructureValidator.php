<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

use Bitrix\Crm\V2\Internal\Entity\Binding\Binding;
use Bitrix\Crm\V2\Internal\Entity\Binding\BindingObject;
use Bitrix\Crm\V2\Internal\Exception\Binding\RuleViolation;
use Bitrix\Crm\V2\Public\OwnerType;

final class StructureValidator
{
	public function __construct(
		private readonly SourceCatalog $catalog = new SourceCatalog(),
		private readonly ParentRelationPolicy $parents = new ParentRelationPolicy(),
	)
	{
	}

	public function validate(Binding $next, ?Binding $previous): void
	{
		$title = $this->normalizeTitle($next->title);
		$types = array_fill_keys($this->catalog->getTypes(), true);
		$oldIds = [];
		foreach ($previous?->objects ?? [] as $object)
		{
			$this->assertObject($object);
			$oldIds[$object->id] = true;
		}
		$ids = [];
		$titles = [];
		$codes = [];
		$sources = [];
		$normalizedTitles = [];
		$objects = array_values($next->objects);
		foreach ($objects as $index => $object)
		{
			$this->assertObject($object);
			if ($object->id !== null)
			{
				if ($object->id <= 0 || !isset($oldIds[$object->id]) || isset($ids[$object->id]))
				{
					throw new RuleViolation('INVALID_OBJECT_ID');
				}
				$ids[$object->id] = $index;
			}
			$normalizedTitles[$index] = $this->normalizeTitle($object->title);
			$foldedTitle = mb_strtolower($normalizedTitles[$index]);
			if (isset($titles[$foldedTitle]))
			{
				throw new RuleViolation('DUPLICATE_TITLE');
			}
			$titles[$foldedTitle] = true;
			if (preg_match('/^[A-Z0-9_]{1,64}$/D', $object->code) !== 1)
			{
				throw new RuleViolation('INVALID_CODE');
			}
			if (isset($codes[$object->code]))
			{
				throw new RuleViolation('DUPLICATE_CODE');
			}
			$codes[$object->code] = $index;
			$this->assertType($object->sourceTypeId, $types);
			if (isset($sources[$object->sourceTypeId]))
			{
				throw new RuleViolation('DUPLICATE_SOURCE');
			}
			$sources[$object->sourceTypeId] = true;
		}
		$connections = [];
		foreach ($next->connectedTypes as $type)
		{
			$this->assertType($type, $types);
			$connections[$type] = $type;
		}
		sort($connections, SORT_NUMERIC);
		$children = [];
		$edges = [];
		$parentIndexes = [];
		foreach ($objects as $index => $object)
		{
			$parentIndex = null;
			if ($object->parentCode !== null)
			{
				if (!isset($codes[$object->parentCode]))
				{
					throw new RuleViolation('INVALID_PARENT');
				}
				$parentIndex = $codes[$object->parentCode];
			}
			if ($object->parentId !== null)
			{
				if ($object->parentId <= 0 || !isset($ids[$object->parentId])
					|| ($parentIndex !== null && $parentIndex !== $ids[$object->parentId]))
				{
					throw new RuleViolation('INVALID_PARENT');
				}
				$parentIndex = $ids[$object->parentId];
			}
			$parentIndexes[$index] = $parentIndex;
			if ($parentIndex !== null)
			{
				$edges[] = [$objects[$parentIndex]->sourceTypeId, $object->sourceTypeId];
			}
			$children[$parentIndex ?? -1][] = $index;
		}
		$this->assertAcyclic($parentIndexes);
		foreach ($children as &$siblings)
		{
			usort($siblings, static function (int $a, int $b) use ($objects): int {
				return ($objects[$a]->sort <=> $objects[$b]->sort)
					?: (($objects[$a]->id ?? PHP_INT_MAX) <=> ($objects[$b]->id ?? PHP_INT_MAX))
					?: ($a <=> $b);
			});
		}
		unset($siblings);
		$order = [];
		$sorts = [];
		$visit = function (int $parent, int $depth) use (&$visit, &$order, &$sorts, $children, $objects): void {
			foreach ($children[$parent] ?? [] as $sort => $index)
			{
				if ($depth > 5)
				{
					throw new RuleViolation('DEPTH_EXCEEDED');
				}
				$order[] = $index;
				$sorts[$index] = $sort;
				$visit($index, $depth + 1);
			}
		};
		$visit(-1, 1);
		if (!$this->parents->allowsAll($edges))
		{
			throw new RuleViolation('RELATION_MISSING');
		}
		$ordered = [];
		foreach ($order as $index)
		{
			$object = $objects[$index];
			$object->title = $normalizedTitles[$index];
			$object->sort = $sorts[$index];
			$parentIndex = $parentIndexes[$index];
			$object->parentCode = $parentIndex === null ? null : $objects[$parentIndex]->code;
			$object->parentId = $parentIndex === null ? null : $objects[$parentIndex]->id;
			$ordered[] = $object;
		}
		$next->title = $title;
		$next->objects = $ordered;
		$next->connectedTypes = $connections;
	}

	private function normalizeTitle(string $title): string
	{
		$title = trim($title);
		if ($title === '' || mb_strlen($title) > 255)
		{
			throw new RuleViolation('INVALID_TITLE');
		}

		return $title;
	}

	private function assertObject(mixed $object): void
	{
		if (!$object instanceof BindingObject)
		{
			throw new \TypeError('Expected a binding object.');
		}
	}

	/** @param array<int, true> $types */
	private function assertType(mixed $type, array $types): void
	{
		if (!is_int($type))
		{
			throw new \TypeError('Expected a CRM type identifier.');
		}
		if (!isset($types[$type]))
		{
			throw new RuleViolation(OwnerType::isPossibleSmartProcessTypeId($type)
				? 'TYPE_NOT_FOUND' : 'UNSUPPORTED_TYPE');
		}
	}

	/** @param array<int, ?int> $parents */
	private function assertAcyclic(array $parents): void
	{
		$complete = [];
		foreach ($parents as $start => $parent)
		{
			$path = [];
			$index = $start;
			while (!isset($complete[$index]))
			{
				if (isset($path[$index]))
				{
					throw new RuleViolation('CYCLE');
				}
				$path[$index] = true;
				$parent = $parents[$index];
				if ($parent === null)
				{
					break;
				}
				$index = $parent;
			}
			$complete += $path;
		}
	}
}
