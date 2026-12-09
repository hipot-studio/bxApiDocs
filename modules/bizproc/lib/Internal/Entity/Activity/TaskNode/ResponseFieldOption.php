<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * An option of a list response field (DTO-01). The pair [id, title] is the shape
 * Bizproc\BaseType\Select accepts as it is, and a list keeps the order of the options through any
 * json encoding. The id is what the answer of the executor and the dependency map are written by,
 * so it survives the renaming of the option.
 */
final readonly class ResponseFieldOption implements Arrayable
{
	public function __construct(
		public string $id,
		public string $title,
	) {}

	public static function tryFromArray(mixed $raw): ?self
	{
		if (!is_array($raw) || count($raw) !== 2)
		{
			return null;
		}

		$id = $raw[0] ?? null;
		$title = $raw[1] ?? null;

		if (!is_string($id) || $id === '' || !is_string($title) || $title === '')
		{
			return null;
		}

		return new self($id, $title);
	}

	public function toArray(): array
	{
		return [$this->id, $this->title];
	}
}
