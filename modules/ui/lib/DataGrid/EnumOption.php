<?php

namespace Bitrix\UI\DataGrid;

final class EnumOption
{
	/** A colour of its own, like the colour of a CRM stage: #RRGGBB, anything else is dropped. */
	public readonly ?string $color;

	public function __construct(
		public readonly string $id,
		public readonly string $text,
		public readonly LabelStyle $style = LabelStyle::Tinted,
		public readonly ?StageSemantics $semantics = null,
		?string $color = null,
	)
	{
		$this->color = self::normalizeColor($color);
	}

	private static function normalizeColor(?string $color): ?string
	{
		if ($color === null || !preg_match('/^#?([0-9a-f]{6})$/i', trim($color), $matches))
		{
			return null;
		}

		return '#' . strtoupper($matches[1]);
	}

	public function toArray(): array
	{
		$result = [
			'id' => $this->id,
			'text' => $this->text,
			'style' => $this->style->value,
		];

		if ($this->semantics !== null)
		{
			$result['semantics'] = $this->semantics->value;
		}

		if ($this->color !== null)
		{
			$result['color'] = $this->color;
		}

		return $result;
	}
}
