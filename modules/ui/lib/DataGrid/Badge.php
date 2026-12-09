<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Ui\Public\Enum\IconSet\Outline;

/**
 * A badge after the name of an item: a label of the style, or, given an icon, the icon alone with the
 * text as its hint and its accessible name.
 */
final class Badge
{
	public function __construct(
		public readonly string $text,
		public readonly LabelStyle $style = LabelStyle::TintedNoAccent,
		public readonly ?Outline $icon = null,
		public readonly BadgeTone $tone = BadgeTone::Default,
	)
	{
	}

	public function toArray(): array
	{
		$result = [
			'text' => $this->text,
			'style' => $this->style->value,
		];

		if ($this->icon !== null)
		{
			$result['icon'] = $this->icon->value;
			$result['tone'] = $this->tone->value;
		}

		return $result;
	}
}
