<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Dto\Comment;

use Bitrix\Main\Type\Contract\Arrayable;
use Bitrix\Timeman\V2\Internal\Entity\Trait\MapTypeTrait;
use Bitrix\Timeman\V2\Public\Dto\PlainTextSanitizer;

/**
 * A comment to a full report or to a workday record: the entity is the report or the record it belongs to.
 * The source text is kept as written, the plain text is cleaned the same way as the plain text of a report and
 * holds no HTML tag. A text that was not read is null, the same as a plain text nobody asked for.
 */
final class Comment implements Arrayable
{
	use MapTypeTrait;

	public function __construct(
		public readonly int $id,
		public readonly int $entityId,
		public readonly int $authorId,
		public readonly ?string $text,
		public readonly ?string $textPlain,
		public readonly int $createdAt,
	)
	{
	}

	public function getId(): int
	{
		return $this->id;
	}

	/**
	 * The plain text of a comment: no BB codes and no HTML tags, the name of a mention kept.
	 */
	public static function makePlainText(string $text): string
	{
		return PlainTextSanitizer::removeTags(self::mapPlainText(['text' => $text], 'text', '') ?? '');
	}

	public static function mapFromArray(array $props): static
	{
		$text = self::mapString($props, 'text', '') ?? '';

		return new self(
			id: self::mapInteger($props, 'id', 0) ?? 0,
			entityId: self::mapInteger($props, 'entityId', 0) ?? 0,
			authorId: self::mapInteger($props, 'authorId', 0) ?? 0,
			text: $text,
			textPlain: self::makePlainText($text),
			createdAt: self::mapInteger($props, 'createdAt', 0) ?? 0,
		);
	}

	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'entityId' => $this->entityId,
			'authorId' => $this->authorId,
			'text' => $this->text,
			'textPlain' => $this->textPlain,
			'createdAt' => $this->createdAt,
		];
	}
}
