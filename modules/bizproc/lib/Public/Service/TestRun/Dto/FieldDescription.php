<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TestRun\Dto;

use Bitrix\Bizproc\Public\Service\TestRun\InitialValueResolver;

final class FieldDescription
{
	/**
	 * @param array $property Normalized presentation of the field, `FieldType::normalizeProperty`.
	 * @param mixed $lastValue Value of the last real firing of the node, null when there was none.
	 * @param array $usedIn Nodes referring to the field, `[['blockId' => string, 'title' => string]]`.
	 * @param mixed $value Initial value of the form, null when the field starts empty.
	 * @param string $valueSource Where the initial value comes from, {@see InitialValueResolver}::SOURCE_*.
	 * @param string $inputMode `time` for an output the run enters as a moment, `''` otherwise.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $title,
		public readonly array $property,
		public readonly mixed $lastValue = null,
		public readonly array $usedIn = [],
		public readonly mixed $value = null,
		public readonly string $valueSource = InitialValueResolver::SOURCE_EMPTY,
		public readonly string $inputMode = '',
	)
	{
	}

	public function toArray(): array
	{
		return [
			'name' => $this->name,
			'title' => $this->title,
			'property' => $this->property,
			'lastValue' => $this->lastValue,
			'usedIn' => $this->usedIn,
			'value' => $this->value,
			'valueSource' => $this->valueSource,
			'inputMode' => $this->inputMode,
		];
	}
}
