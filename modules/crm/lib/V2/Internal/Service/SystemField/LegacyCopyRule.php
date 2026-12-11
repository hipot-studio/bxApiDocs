<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Item;

/**
 * What the copy of a legacy card does with the fields closed to the one who copies. A field closed both in
 * the pipeline of the source and in the pipeline of the copy is carried: its value comes from the source
 * alone. A field closed in the pipeline of the source alone is withheld: in the pipeline of the copy they
 * would read it. The names are those of the legacy dictionary, the types of a multifield among them.
 *
 * @internal
 */
final class LegacyCopyRule
{
	/** The dictionary names the id of an address; a form may send the address itself as an object. */
	private const ADDRESS_ID_SUFFIX = '_LOC_ADDR_ID';
	private const ADDRESS_OBJECT_SUFFIX = '_LOC_ADDR';

	/**
	 * @param list<string> $carried
	 * @param list<string> $withheld
	 */
	public function __construct(
		private readonly array $carried,
		private readonly array $withheld,
	)
	{
	}

	/**
	 * The form without what it sent for the carried fields. Applied before the merge of the source.
	 *
	 * @param array<string, mixed> $form
	 * @return array<string, mixed>
	 */
	public function withoutSubstitutes(array $form): array
	{
		if ($this->carried === [])
		{
			return $form;
		}

		$carried = array_fill_keys($this->carried, true);
		foreach ($this->carried as $name)
		{
			// The object of an address overwrites the parts of the address when it is stored.
			if (str_ends_with($name, self::ADDRESS_ID_SUFFIX))
			{
				$prefix = substr($name, 0, -strlen(self::ADDRESS_ID_SUFFIX));
				$carried[$prefix . self::ADDRESS_OBJECT_SUFFIX] = true;
			}
		}

		$form = array_diff_key($form, $carried);
		if (is_array($form[Item::FIELD_NAME_FM] ?? null))
		{
			$form[Item::FIELD_NAME_FM] = array_diff_key($form[Item::FIELD_NAME_FM], $carried);
		}

		return $form;
	}

	/**
	 * The copy after the merge. The merge skips the multifields of the source as a whole once the form sent
	 * any of its own, so a carried type is put in here.
	 *
	 * @param array<string, mixed> $copy the fields of the copy after the source is merged into the form
	 * @param array<string, mixed> $form the form the merge started with
	 * @param array<string, mixed> $source the fields of the source the merge read
	 * @return array<string, mixed>
	 */
	public function applyTo(array $copy, array $form, array $source): array
	{
		$formMultifields = is_array($form[Item::FIELD_NAME_FM] ?? null) ? $form[Item::FIELD_NAME_FM] : [];
		foreach ($this->withheld as $name)
		{
			if (!array_key_exists($name, $form))
			{
				unset($copy[$name]);
			}

			if (!isset($formMultifields[$name]) && is_array($copy[Item::FIELD_NAME_FM] ?? null))
			{
				unset($copy[Item::FIELD_NAME_FM][$name]);
			}
		}

		$sourceMultifields = is_array($source[Item::FIELD_NAME_FM] ?? null) ? $source[Item::FIELD_NAME_FM] : [];
		foreach ($this->carried as $name)
		{
			if (is_array($copy[Item::FIELD_NAME_FM] ?? null))
			{
				unset($copy[Item::FIELD_NAME_FM][$name]);
			}

			$values = self::asNewValues($sourceMultifields[$name] ?? null);
			if ($values !== [])
			{
				$copy[Item::FIELD_NAME_FM][$name] = $values;
			}
		}

		return $copy;
	}

	/**
	 * @return array<string, array{VALUE: string, VALUE_TYPE: string}> the way a form sends new values
	 */
	private static function asNewValues(mixed $values): array
	{
		$result = [];
		foreach (is_array($values) ? $values : [] as $value)
		{
			$text = is_array($value) ? trim((string)($value['VALUE'] ?? '')) : '';
			if ($text !== '')
			{
				$result['n' . (count($result) + 1)] = [
					'VALUE' => $text,
					'VALUE_TYPE' => (string)($value['VALUE_TYPE'] ?? ''),
				];
			}
		}

		return $result;
	}
}
