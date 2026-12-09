<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\File;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Workflow\Template\SourceType;

/**
 * Resolves the value of a «Disk» attachment of an activity into ids of Disk objects and tells who vouches for them.
 *
 * The value is a flat list of ids chosen by hand and of whole expressions. Expressions are parsed the way
 * a property is read, with no type modifier, so an int result (an ObjectId) comes as it is. A value of a source
 * of the type «file» is an id of b_file and is never taken: its number may match an id of a foreign Disk object.
 * Every element of the list is classified on its own and takes the origin of its weakest source: what the template
 * vouches for is trusted, what the data of the process gives is untrusted, and an unknown source is untrusted.
 * Rights are not checked here: every consumer applies the policy of its «Disk» mode.
 */
final class DiskAttachmentValueResolver
{
	private const FILE_TYPE = 'file';
	private const DISK_FILE_TYPE = 'S:DiskFile';

	// the order is the strength: an element takes the greatest origin among its sources
	private const TRUSTED = 0;
	private const UNTRUSTED = 1;
	private const DROPPED = 2;

	/** Objects the runtime answers by itself: an activity of the workflow never goes by these names. */
	private const SERVICE_OBJECTS = [
		'Workflow',
		'User',
		SourceType::System,
		'Template',
		SourceType::Parameter,
		SourceType::Variable,
		SourceType::Constant,
		SourceType::GlobalConstant,
		SourceType::GlobalVariable,
		SourceType::DocumentField,
		SourceType::Input,
	];

	/**
	 * @param mixed $rawValue The property as the template carries it, with no expression substitution.
	 */
	public function resolve(\CBPActivity $activity, mixed $rawValue): DiskAttachmentIds
	{
		// a nested or keyed element is flattened first: a formula is classified only as a string of the list
		$items = \CBPHelper::flatten($rawValue);

		$trusted = [];
		$untrusted = [];
		foreach ($items as $item)
		{
			[$origin, $ids] = $this->resolveItem($activity, $item);
			foreach ($ids as $id)
			{
				if ($origin === self::TRUSTED)
				{
					$trusted[$id] = $id;
				}
				else
				{
					$untrusted[$id] = $id;
				}
			}
		}

		// the template has vouched for such an id already
		$untrusted = array_diff_key($untrusted, $trusted);

		return new DiskAttachmentIds(array_values($trusted), array_values($untrusted));
	}

	/**
	 * @return array{0: int, 1: list<int>} the origin of the element and the ids it gives
	 */
	private function resolveItem(\CBPActivity $activity, mixed $item): array
	{
		$origin = is_string($item) ? $this->classifyFormulaReferences($activity, $item) : self::TRUSTED;
		if ($origin === self::DROPPED)
		{
			return [self::DROPPED, []];
		}

		$parsed = $activity->parseValue(
			$item,
			null,
			function ($objectName, $fieldName, $property, $result) use ($activity, &$origin) {
				$sourceOrigin = $this->classifySource($activity, (string)$objectName, (string)$fieldName, $property);
				$origin = max($origin, $sourceOrigin);

				return $sourceOrigin === self::DROPPED ? null : $result;
			},
		);

		if ($origin === self::DROPPED)
		{
			return [self::DROPPED, []];
		}

		$ids = [];
		foreach (\CBPHelper::makeArrayFlat($this->unwrapValues($parsed)) as $value)
		{
			// the calculator gives a number of a formula as a float
			if (is_float($value) && is_finite($value) && floor($value) === $value && $value <= PHP_INT_MAX)
			{
				$value = (int)$value;
			}

			$id = self::toPositiveId($value);
			if ($id !== null)
			{
				$ids[] = $id;
			}
		}

		return [$origin, $ids];
	}

	/**
	 * The calculator resolves its variables without the decorator, so the references of a formula are read one by one
	 * and the formula takes the origin of the weakest of them. A formula with no reference is a part of the template.
	 */
	private function classifyFormulaReferences(\CBPActivity $activity, string $value): int
	{
		$isFormula = preg_match(\CBPActivity::CalcPattern, $value)
			|| preg_match(\CBPActivity::CalcInlinePattern, $value);
		if (!$isFormula || !preg_match_all(\CBPActivity::ValueInlinePattern, $value, $references, PREG_SET_ORDER))
		{
			return self::TRUSTED;
		}

		$origin = self::TRUSTED;
		foreach ($references as $reference)
		{
			$referenceOrigin = null;
			$activity->parseValue(
				'{=' . $reference['object'] . ':' . $reference['field'] . '}',
				null,
				function ($objectName, $fieldName, $property, $result) use ($activity, &$referenceOrigin) {
					$referenceOrigin = $this->classifySource(
						$activity,
						(string)$objectName,
						(string)$fieldName,
						$property,
					);

					return $result;
				},
			);

			// an empty value reaches no decorator: its object alone tells the origin
			$referenceOrigin ??= $this->classifySource($activity, $reference['object'], $reference['field'], null);
			$origin = max($origin, $referenceOrigin);
			if ($origin === self::DROPPED)
			{
				break;
			}
		}

		return $origin;
	}

	/**
	 * The type of the source goes first: a value of the type S:DiskFile is an id of a Disk object whatever holds it.
	 * A result of an activity is trusted, a field of a document read through such a result is not.
	 */
	private function classifySource(\CBPActivity $activity, string $objectName, string $fieldName, mixed $property): int
	{
		$type = is_array($property) ? ($property['Type'] ?? null) : null;
		if ($type === self::FILE_TYPE)
		{
			return self::DROPPED;
		}

		if ($type === self::DISK_FILE_TYPE || $objectName === SourceType::Constant)
		{
			return self::TRUSTED;
		}

		if ($objectName === '' || in_array($objectName, self::SERVICE_OBJECTS, true))
		{
			return self::UNTRUSTED;
		}

		$source = $activity->workflow?->getActivityByName($objectName);
		if ($source !== null && !$this->readsFieldBehindResult($activity, $source, $fieldName))
		{
			return self::TRUSTED;
		}

		return self::UNTRUSTED;
	}

	/**
	 * Tells a field of a document, read through a result of the type «document» ({=A1:Document.UF_X}), from
	 * the result itself, the way {@see \Bitrix\Bizproc\Runtime\Mixins\ActivityRuntimePropertyGetter} does:
	 * a dotted name that is no result of the activity goes to the field after the dot. When the result before the dot
	 * has no known type, what is read is unknown as well.
	 */
	private function readsFieldBehindResult(\CBPActivity $activity, \CBPActivity $source, string $fieldName): bool
	{
		if (!str_contains($fieldName, '.') || $this->getResultType($activity, $source, $fieldName) !== null)
		{
			return false;
		}

		$baseType = $this->getResultType($activity, $source, strstr($fieldName, '.', true));

		return $baseType === null || ($baseType['Type'] ?? null) === FieldType::DOCUMENT;
	}

	/**
	 * The runtime takes the type of a result from the snapshot of the flow first, then from the activity.
	 */
	private function getResultType(\CBPActivity $activity, \CBPActivity $source, string $name): ?array
	{
		$snapshot = $activity->getFlowAdmission()?->getPropertyContextField($source->getName(), $name);
		$type = $snapshot['type'] ?? $source->getPropertyType($name);

		return is_array($type) ? $type : null;
	}

	/**
	 * The rule of storing a «Disk» attachment: positive ids and whole expressions, flat, without repeats,
	 * in the original order. Everything else is dropped.
	 *
	 * @return list<int|string>
	 */
	public static function normalizeStoredValues(array $values): array
	{
		$result = [];
		array_walk_recursive(
			$values,
			static function ($value) use (&$result): void {
				$id = self::toPositiveId($value);
				if ($id !== null)
				{
					$result['i' . $id] = $id;

					return;
				}

				if (is_string($value) && \CBPActivity::isExpression($value))
				{
					$expression = trim($value);
					$result['s' . $expression] = $expression;
				}
			},
		);

		return array_values($result);
	}

	private static function toPositiveId(mixed $value): ?int
	{
		if (is_int($value))
		{
			$id = $value;
		}
		elseif (is_string($value) && preg_match('/^\s*\d+\s*$/', $value))
		{
			$id = (int)$value;
		}
		else
		{
			return null;
		}

		return $id > 0 ? $id : null;
	}

	/**
	 * A single value may come as ['VALUE' => id], the way some types convert it. Nulls left by the decorator
	 * are removed as well.
	 */
	private function unwrapValues(mixed $value): mixed
	{
		if (!is_array($value))
		{
			return $value;
		}

		if (array_key_exists('VALUE', $value))
		{
			return $this->unwrapValues($value['VALUE']);
		}

		$result = [];
		foreach ($value as $item)
		{
			$item = $this->unwrapValues($item);
			if ($item !== null)
			{
				$result[] = $item;
			}
		}

		return $result;
	}
}
