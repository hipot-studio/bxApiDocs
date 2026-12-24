<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Activity;

use Bitrix\Bizproc\Activity\PropertiesDialog;

/**
 * The fields of the settings form of an activity against the properties the activity runs with. A field of the
 * properties map that declares a Getter or a Setter keeps its value in other properties than the one of its name:
 * the recipients of a mail live in MailUserToArray, while MailUserTo holds only the literal addresses. Such a field
 * is read through its Getter and written through its Setter, the rest are the properties of their names.
 *
 * A Getter without a Setter has no way back: what it reads may be nested in another property or be a text of
 * a map, so a value of the form written into the property of its name would never reach the activity. Such
 * a field is not writable.
 */
final class ActivityPropertyAccessors
{
	/**
	 * @param array<array-key, mixed> $map the properties map of the activity with its accessors,
	 *        {@see ActivityPropertyPassports}
	 */
	public function __construct(private readonly array $map)
	{
	}

	/** The value of the field as the settings form shows it for the node. */
	public function formValueOf(string $name, array $node): mixed
	{
		$getter = $this->accessorOf($name, 'Getter');

		return $getter === null
			? $node['Properties'][$name] ?? null
			: $getter(new PropertiesDialog('', []), ['Id' => $name, ...$this->map[$name]], $node, false)
		;
	}

	public function isWritable(string $name): bool
	{
		return $this->accessorOf($name, 'Setter') !== null || $this->accessorOf($name, 'Getter') === null;
	}

	/**
	 * The properties of the node the values of its fields are written to; a field that is not writable is left out.
	 *
	 * A Setter is given the value and the properties of the node with what is written before it, so a field nested
	 * in a property keeps its neighbours. Once a Setter has a value to write, every Setter of the map is called,
	 * the fields left without a value with their value in the node: one Setter may build a property out of several
	 * fields, and a field written alone would wipe the others out of it. Only the properties the Setters of the
	 * given values write are taken, each as written last: a field left as in the node rewrites nothing of its own.
	 *
	 * @param array<string, mixed> $values by the names of the fields
	 * @return array<string, mixed> by the names of the properties
	 */
	public function propertiesOf(array $values, array $node): array
	{
		$values = array_filter(
			$values,
			fn(string|int $name): bool => $this->isWritable((string)$name),
			ARRAY_FILTER_USE_KEY,
		);

		$setters = [];
		foreach (array_keys($this->map) as $name)
		{
			$setter = $this->accessorOf((string)$name, 'Setter');
			if ($setter !== null)
			{
				$setters[(string)$name] = $setter;
			}
		}

		if (array_intersect_key($setters, $values) === [])
		{
			return $values;
		}

		$written = [];
		$taken = [];
		foreach ($setters as $name => $setter)
		{
			$hasValue = array_key_exists($name, $values);
			$properties = $setter(
				$hasValue ? $values[$name] : $this->formValueOf($name, $node),
				array_replace((array)($node['Properties'] ?? []), $written),
			);
			if (is_array($properties))
			{
				$written = array_replace($written, $properties);
				$taken = $hasValue ? array_replace($taken, array_fill_keys(array_keys($properties), true)) : $taken;
			}
		}

		return array_replace(array_intersect_key($written, $taken), array_diff_key($values, $setters));
	}

	private function accessorOf(string $name, string $kind): ?\Closure
	{
		$property = $this->map[$name] ?? null;
		$accessor = is_array($property) ? ($property[$kind] ?? null) : null;

		return $accessor instanceof \Closure ? $accessor : null;
	}
}
