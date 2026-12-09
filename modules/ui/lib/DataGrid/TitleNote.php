<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Ui\Public\Enum\IconSet\Outline;

/**
 * The last line of a name: the value of a field in a chip, with the icon of the field. The caption of the field
 * is not shown: the grid puts it into the hint and reads it with the value.
 */
final class TitleNote
{
	public function __construct(
		public readonly string $caption,
		public readonly string $text,
		public readonly LabelStyle $style = LabelStyle::TintedNoAccent,
		public readonly string $hint = '',
		public readonly ?Outline $icon = null,
	)
	{
	}

	public function toArray(): array
	{
		$result = [
			'caption' => $this->caption,
			'text' => $this->text,
			'style' => $this->style->value,
		];

		if ($this->hint !== '')
		{
			$result['hint'] = $this->hint;
		}

		if ($this->icon !== null)
		{
			$result['icon'] = $this->icon->value;
		}

		return $result;
	}
}
