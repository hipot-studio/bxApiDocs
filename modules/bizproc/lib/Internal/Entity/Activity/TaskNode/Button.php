<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * A button of the task node (DTO-01): the answer the executor gives and the branch the process
 * continues by. Id is the result code, Slot binds the button to an output port (MAP-01), Sort is
 * the display order and the tie-break priority.
 */
final readonly class Button implements Arrayable
{
	public function __construct(
		public string $id,
		public int $slot,
		public string $title,
		public ButtonStyle $style,
		public int $sort,
	) {}

	public static function tryFromArray(mixed $raw): ?self
	{
		if (!is_array($raw))
		{
			return null;
		}

		$id = $raw['Id'] ?? null;
		$title = $raw['Title'] ?? null;
		$slot = $raw['Slot'] ?? null;
		$style = ButtonStyle::tryFrom((string)($raw['Style'] ?? ''));

		if (
			!is_string($id) || $id === ''
			|| !is_string($title) || $title === ''
			|| !is_numeric($slot)
			|| $style === null
		)
		{
			return null;
		}

		return new self(
			$id,
			(int)$slot,
			$title,
			$style,
			is_numeric($raw['Sort'] ?? null) ? (int)$raw['Sort'] : 0,
		);
	}

	public function toArray(): array
	{
		return [
			'Id' => $this->id,
			'Slot' => $this->slot,
			'Title' => $this->title,
			'Style' => $this->style->value,
			'Sort' => $this->sort,
		];
	}
}
