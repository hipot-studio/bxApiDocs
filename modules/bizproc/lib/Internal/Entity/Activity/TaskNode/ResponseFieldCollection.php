<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

use Bitrix\Bizproc\Internal\Entity\AbstractCollection;
use Bitrix\Main\Type\Contract\Arrayable;

/**
 * @extends AbstractCollection<ResponseField>
 */
final class ResponseFieldCollection extends AbstractCollection implements Arrayable
{
	/**
	 * Every field is rendered by the task form and travels in the parameters of every task the node creates,
	 * so the list is bounded on the server as well and not by the constructor of the form alone.
	 */
	public const MAX_FIELDS = 20;

	protected function isValidItem(mixed $item): bool
	{
		return $item instanceof ResponseField;
	}

	/**
	 * Fields the answer by this button cannot be given without (AC-018). The verdict is per button and
	 * not per field, because the very same field is optional for one button and mandatory for another.
	 *
	 * @return list<ResponseField>
	 */
	public function requiredForButton(string $buttonId): array
	{
		return array_values(
			array_filter(
				$this->items,
				static fn(ResponseField $field) => in_array($buttonId, $field->requiredForButtons, true),
			),
		);
	}

	public function toArray(): array
	{
		return array_map(static fn(ResponseField $item) => $item->toArray(), $this->items);
	}
}
