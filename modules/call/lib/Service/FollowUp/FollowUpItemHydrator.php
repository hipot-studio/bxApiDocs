<?php

declare(strict_types=1);

namespace Bitrix\Call\Service\FollowUp;

use Bitrix\Call\DTO\FollowUp\FollowUpDto;
use Bitrix\Call\Service\FollowUpReader;
use Bitrix\Main\ArgumentException;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Turns a follow-up of a source, an item in the form of call.followup, into the FollowUpDto a call gives.
 *
 * `callId` and `tracks[].callId` move into the range of call ids of the source. The keys follow the select by the
 * rules of {@see FollowUpReader} for a call: a path of the select is there even when the source does not know it, as
 * null, and a field out of the select is not; the full form (no select) has every field but `source`. `source` is
 * named by call, the item never names it.
 */
final class FollowUpItemHydrator
{
	/** @var array<string, array<string, array{dto: ?string, element: ?string}>> the public fields of a DTO class */
	private static array $shapes = [];

	public function __construct(private readonly FollowUpReader $reader = new FollowUpReader())
	{
	}

	/**
	 * Builds the FollowUpDto of a follow-up of a source.
	 *
	 * @param array<string, mixed> $item the follow-up as the source gives it, its ids local
	 * @param string $code the code of the source
	 * @param array<string, bool>|null $paths the paths of the select, as {@see FollowUpReader::validateSelect()} gives
	 *     them; null - the full form of call.followup.get
	 * @throws ArgumentException for a source without a range of call ids or a negative local id
	 */
	public function toDto(array $item, string $code, ?array $paths): FollowUpDto
	{
		unset($item[FollowUpReader::FIELD_SOURCE]);
		$item = $this->shiftIds($item, $code);

		$dto = new FollowUpDto();
		if ($paths === null)
		{
			$this->fill($dto, $item);
			$this->reader->markDtoFullyExplicit($dto);

			return $dto;
		}

		$this->fill($dto, $this->pickSelected($item, $paths));
		if (isset($paths[FollowUpReader::FIELD_SOURCE]))
		{
			$dto->source = $code;
		}
		$this->reader->applyExplicitOutputFields($dto, $paths);

		return $dto;
	}

	private function shiftIds(array $item, string $code): array
	{
		if (is_int($item['callId'] ?? null))
		{
			$item['callId'] = FollowUpSources::publicId($code, $item['callId']);
		}
		if (is_array($item['tracks'] ?? null))
		{
			foreach ($item['tracks'] as $index => $track)
			{
				if (is_array($track) && is_int($track['callId'] ?? null))
				{
					$item['tracks'][$index]['callId'] = FollowUpSources::publicId($code, $track['callId']);
				}
			}
		}

		return $item;
	}

	/**
	 * The fields of $item the select asks for; of a block asked for by its sub-fields, these sub-fields only.
	 *
	 * @param array<string, bool> $paths
	 */
	private function pickSelected(array $item, array $paths): array
	{
		$values = [];
		foreach ($this->reader->topLevelPathKeys($paths) as $field)
		{
			if (!array_key_exists($field, $item))
			{
				continue;
			}

			$value = $item[$field];
			$subFields = $this->reader->subPathKeys($paths, $field);
			if (!isset($paths[$field]) && $subFields !== [] && is_array($value))
			{
				$value = array_intersect_key($value, array_flip($subFields));
			}
			$values[$field] = $value;
		}

		return $values;
	}

	/**
	 * Sets the fields of $dto from $values: a nested DTO from an array, a list of DTOs from a list of arrays. A key the
	 * DTO has no field for is skipped; a field given is kept even when null.
	 */
	private function fill(Dto $dto, array $values): void
	{
		$shape = self::getShape($dto::class);
		$given = [];
		foreach ($values as $field => $value)
		{
			if (!isset($shape[$field]))
			{
				continue;
			}

			$dto->{$field} = $this->hydrateValue($shape[$field], $value);
			$given[] = $field;
		}

		if (method_exists($dto, 'setExplicitFields'))
		{
			$dto->setExplicitFields($given);
		}
	}

	/**
	 * @param array{dto: ?string, element: ?string} $kind
	 */
	private function hydrateValue(array $kind, mixed $value): mixed
	{
		if (!is_array($value))
		{
			return $value;
		}
		if ($kind['dto'] !== null)
		{
			return $this->hydrateNested($kind['dto'], $value);
		}
		if ($kind['element'] !== null)
		{
			$elements = [];
			foreach ($value as $element)
			{
				$elements[] = is_array($element) ? $this->hydrateNested($kind['element'], $element) : $element;
			}

			return $elements;
		}

		return $value;
	}

	private function hydrateNested(string $class, array $values): Dto
	{
		$dto = new $class();
		$this->fill($dto, $values);

		return $dto;
	}

	/**
	 * @return array<string, array{dto: ?string, element: ?string}> the public fields of $class: the DTO class of a
	 *     nested DTO, the DTO class of the elements of a list
	 */
	private static function getShape(string $class): array
	{
		if (isset(self::$shapes[$class]))
		{
			return self::$shapes[$class];
		}

		$shape = [];
		foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property)
		{
			if ($property->isStatic())
			{
				continue;
			}

			$type = $property->getType();
			$typeName = $type instanceof \ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;
			$element = null;
			foreach ($property->getAttributes(ElementType::class) as $attribute)
			{
				$element = $attribute->newInstance()->type;
			}
			$shape[$property->getName()] = [
				'dto' => $typeName !== null && is_subclass_of($typeName, Dto::class) ? $typeName : null,
				'element' => $element !== null && is_subclass_of($element, Dto::class) ? $element : null,
			];
		}

		return self::$shapes[$class] = $shape;
	}
}
