<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * A button of the task node (DTO-01): the answer the executor gives. Id is the result code and the identity
 * of the answer, the colour of Style is its meaning ({@see ButtonDecision}), Sort is the display order and
 * the tie-break priority. The exit of the node is chosen by the rules, so a button binds to no port.
 */
final readonly class Button implements Arrayable
{
	public function __construct(
		public string $id,
		public string $title,
		public ButtonStyle $style,
		public int $sort,
	) {}

	/**
	 * A key `Slot` of a button saved before the exits went to the rules is ignored.
	 */
	public static function tryFromArray(mixed $raw): ?self
	{
		if (!is_array($raw))
		{
			return null;
		}

		$id = $raw['Id'] ?? null;
		$title = $raw['Title'] ?? null;
		$style = ButtonStyle::tryFrom((string)($raw['Style'] ?? ''));

		if (
			!is_string($id) || $id === ''
			|| !is_string($title) || $title === ''
			|| $style === null
		)
		{
			return null;
		}

		return new self(
			$id,
			$title,
			$style,
			is_numeric($raw['Sort'] ?? null) ? (int)$raw['Sort'] : 0,
		);
	}

	public function decision(): ButtonDecision
	{
		return ButtonDecision::fromStyle($this->style);
	}

	public function toArray(): array
	{
		return [
			'Id' => $this->id,
			'Title' => $this->title,
			'Style' => $this->style->value,
			'Sort' => $this->sort,
		];
	}
}
