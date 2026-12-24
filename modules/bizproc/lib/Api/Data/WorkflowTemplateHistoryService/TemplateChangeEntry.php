<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService;

use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeElementType;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeKind;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeOperation;

final class TemplateChangeEntry
{
	public const TEXT_LENGTH_LIMIT = 60;
	public const VALUE_LENGTH_LIMIT = 1000;
	public const TRUNCATION_MARKER = '...';

	public readonly ?string $elementTitle;
	public readonly ?string $oldValue;
	public readonly ?string $newValue;
	public readonly ?string $settingTitle;
	/** @var list<array{type: string, id: ?string, title: ?string}> */
	public readonly array $path;
	public readonly ?string $usedIn;

	/**
	 * Titles are always bounded; values are bounded by default for journal storage and can stay whole for
	 * an on-demand comparison. The id of an element and the key of a setting are left whole: they point at a
	 * part of the template rather than read as text, and a cut one points at nothing.
	 *
	 * @param string|null $settingKey place of the setting in its block; a block and an activity its rules
	 * run may name two settings alike, and only the key tells one line of the journal from the other
	 * @param int|null $valueLengthLimit null keeps old and new values whole
	 * @param string|null $elementKind kind of the node the line belongs to at the moment of the record:
	 * node, trigger, frame, pool or templateBlock
	 * @param array $path ancestors of the changed part from the block down, each of them
	 * array{type: string, id: ?string, title: ?string} with a TemplateChangeElementType value as the type
	 * @param string|null $usedIn the nodes a renamed or removed key of the process data was used in
	 */
	public function __construct(
		public readonly TemplateChangeElementType $elementType,
		public readonly ?string $elementId,
		?string $elementTitle,
		public readonly TemplateChangeKind $kind,
		?string $oldValue = null,
		?string $newValue = null,
		?string $settingTitle = null,
		public readonly ?string $settingKey = null,
		public readonly ?int $changedTimestamp = null,
		private readonly ?int $valueLengthLimit = self::VALUE_LENGTH_LIMIT,
		public readonly ?string $elementKind = null,
		array $path = [],
		public readonly ?TemplateChangeOperation $operation = null,
		?string $usedIn = null,
	)
	{
		$this->elementTitle = self::boundText($elementTitle);
		$this->oldValue = self::boundValue($oldValue, $this->valueLengthLimit);
		$this->newValue = self::boundValue($newValue, $this->valueLengthLimit);
		$this->settingTitle = self::boundText($settingTitle);
		$this->path = self::boundPath($path);
		$this->usedIn = self::boundText($usedIn);
	}

	private static function boundPath(array $path): array
	{
		$bounded = [];
		foreach ($path as $step)
		{
			$type = is_array($step) ? self::readString($step, 'type') : null;
			if ($type === null)
			{
				continue;
			}

			$bounded[] = [
				'type' => $type,
				'id' => self::readString($step, 'id'),
				'title' => self::boundText(self::readString($step, 'title')),
			];
		}

		return $bounded;
	}

	private static function boundText(
		?string $text,
		?int $lengthLimit = self::TEXT_LENGTH_LIMIT,
	): ?string
	{
		return $text === null || $lengthLimit === null ? $text : TruncateText($text, $lengthLimit);
	}

	/**
	 * Unlike TruncateText, the cut value with its marker fits the limit, so reading a stored line again
	 * leaves it as it is.
	 */
	private static function boundValue(?string $value, ?int $lengthLimit): ?string
	{
		if ($value === null || $lengthLimit === null || mb_strlen($value) <= $lengthLimit)
		{
			return $value;
		}

		$keptLength = max($lengthLimit - mb_strlen(self::TRUNCATION_MARKER), 0);
		$head = mb_substr($value, 0, $keptLength + 1);
		$atWord = preg_replace('/\s+\S*$/u', '', $head);
		$isCutAtWord = is_string($atWord)
			&& $atWord !== $head
			&& mb_strlen($atWord) >= $keptLength - intdiv($lengthLimit, 5)
		;
		$kept = $isCutAtWord ? $atWord : mb_substr($value, 0, $keptLength);

		return $kept . self::TRUNCATION_MARKER;
	}

	public function toArray(): array
	{
		return [
			'elementType' => $this->elementType->value,
			'elementId' => $this->elementId,
			'elementTitle' => $this->elementTitle,
			'kind' => $this->kind->value,
			'oldValue' => $this->oldValue,
			'newValue' => $this->newValue,
			'settingTitle' => $this->settingTitle,
			'settingKey' => $this->settingKey,
			'changedTimestamp' => $this->changedTimestamp,
			'elementKind' => $this->elementKind,
			'path' => $this->path,
			'operation' => $this->operation?->value,
			'usedIn' => $this->usedIn,
		];
	}

	/**
	 * @return self|null null for a stored line the current code cannot read anymore
	 */
	public static function fromArray(array $entry): ?self
	{
		$elementType = self::readString($entry, 'elementType');
		$kind = self::readString($entry, 'kind');

		$operation = self::readString($entry, 'operation');
		$path = $entry['path'] ?? [];

		$elementTypeCase = $elementType === null ? null : TemplateChangeElementType::tryFrom($elementType);
		$kindCase = $kind === null ? null : TemplateChangeKind::tryFrom($kind);

		if ($elementTypeCase === null || $kindCase === null)
		{
			return null;
		}

		return new self(
			$elementTypeCase,
			self::readString($entry, 'elementId'),
			self::readString($entry, 'elementTitle'),
			$kindCase,
			self::readString($entry, 'oldValue'),
			self::readString($entry, 'newValue'),
			self::readString($entry, 'settingTitle'),
			self::readString($entry, 'settingKey'),
			self::readInt($entry, 'changedTimestamp'),
			elementKind: self::readString($entry, 'elementKind'),
			path: is_array($path) ? $path : [],
			operation: $operation === null ? null : TemplateChangeOperation::tryFrom($operation),
			usedIn: self::readString($entry, 'usedIn'),
		);
	}

	private static function readString(array $entry, string $key): ?string
	{
		$value = $entry[$key] ?? null;

		return is_string($value) ? $value : null;
	}

	private static function readInt(array $entry, string $key): ?int
	{
		$value = $entry[$key] ?? null;

		return is_numeric($value) ? (int)$value : null;
	}

	public function withTimestamp(int $timestamp): self
	{
		if ($this->changedTimestamp !== null)
		{
			return $this;
		}

		return new self(
			$this->elementType,
			$this->elementId,
			$this->elementTitle,
			$this->kind,
			$this->oldValue,
			$this->newValue,
			$this->settingTitle,
			$this->settingKey,
			$timestamp,
			$this->valueLengthLimit,
			$this->elementKind,
			$this->path,
			$this->operation,
			$this->usedIn,
		);
	}

	public function withElementKind(?string $elementKind): self
	{
		return new self(
			$this->elementType,
			$this->elementId,
			$this->elementTitle,
			$this->kind,
			$this->oldValue,
			$this->newValue,
			$this->settingTitle,
			$this->settingKey,
			$this->changedTimestamp,
			$this->valueLengthLimit,
			$elementKind,
			$this->path,
			$this->operation,
			$this->usedIn,
		);
	}

	public function withPlace(array $path, ?string $elementTitle): self
	{
		return new self(
			$this->elementType,
			$this->elementId,
			$elementTitle,
			$this->kind,
			$this->oldValue,
			$this->newValue,
			$this->settingTitle,
			$this->settingKey,
			$this->changedTimestamp,
			$this->valueLengthLimit,
			$this->elementKind,
			$path,
			$this->operation,
			$this->usedIn,
		);
	}
}
