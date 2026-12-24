<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Component\GridKit;

use Bitrix\UI\Buttons\AirButtonStyle;
use Bitrix\UI\Buttons\Button;
use Bitrix\UI\Buttons\Size;

final class Cell
{
	public const BUTTON_FILLED = 'filled';
	public const BUTTON_OUTLINE = 'outline';

	private const STUB_SIZE = 120;
	private const STUB_EMPTY = 'mascot-sitting-laptop-front';
	private const STUB_NOTHING = 'mascot-standing-puzzled';

	public static function person(
		string $name,
		?string $photo = null,
		?string $url = null,
		?string $role = null,
	): string
	{
		$withRole = $role !== null && trim($role) !== '';
		$tag = $url === null ? 'span' : 'a';
		$href = $url === null ? '' : ' href="' . htmlspecialcharsbx($url) . '"';

		return '<' . $tag . ' class="stafftrack-gk-person' . ($withRole ? ' --with-role' : '') . '"' . $href . '>'
			. self::face($photo)
			. '<span class="stafftrack-gk-person__body">'
			. '<span class="stafftrack-gk-person__name">' . htmlspecialcharsbx($name) . '</span>'
			. ($withRole ? '<span class="stafftrack-gk-person__role">' . htmlspecialcharsbx($role) . '</span>' : '')
			. '</span>'
			. '</' . $tag . '>';
	}

	/**
	 * @param array<string, string> $data
	 */
	public static function button(
		string $text,
		string $style = self::BUTTON_FILLED,
		?string $disabledHint = null,
		array $data = [],
	): string
	{
		$button = new Button([
			'air' => true,
			'text' => $text,
			'size' => Size::SMALL,
			'style' => $style === self::BUTTON_OUTLINE ? AirButtonStyle::OUTLINE : AirButtonStyle::FILLED,
			'noCaps' => true,
		]);
		foreach ($data as $name => $value)
		{
			$button->addDataAttribute($name, $value);
		}
		if ($disabledHint !== null)
		{
			$button->setDisabled(true);
		}

		$html = $button->render(false);
		if ($disabledHint === null)
		{
			return $html;
		}

		return '<span class="stafftrack-gk-cell-action__off" tabindex="0" role="button" aria-disabled="true"'
			. ' aria-label="' . htmlspecialcharsbx($text . '. ' . $disabledHint) . '"'
			. ' data-ui-tooltip="' . htmlspecialcharsbx($disabledHint) . '">'
			. $html . '</span>';
	}

	public static function emptyStub(
		bool $filtered,
		string $emptyTitle,
		string $emptyText,
		string $nothingTitle,
		string $nothingText,
		string $button = '',
	): string
	{
		return $filtered
			? self::stub($nothingTitle, $nothingText, self::STUB_NOTHING)
			: self::stub($emptyTitle, $emptyText, self::STUB_EMPTY, $button);
	}

	private static function stub(string $title, string $text, string $illustration, string $button = ''): string
	{
		$size = self::STUB_SIZE . 'px';

		return '<div class="stafftrack-gk-stub">'
			. '<div class="ui-illustration --' . htmlspecialcharsbx($illustration) . '"'
			. ' style="--ui-illustration-size: ' . $size . '; width: ' . $size . '; height: ' . $size . ';"></div>'
			. '<div class="stafftrack-gk-stub__title">' . htmlspecialcharsbx($title) . '</div>'
			. '<div class="stafftrack-gk-stub__text">' . htmlspecialcharsbx($text) . '</div>'
			. $button
			. '</div>';
	}

	private static function face(?string $photo): string
	{
		$class = 'stafftrack-gk-person__face';
		if ($photo === null || $photo === '')
		{
			return '<span class="' . $class . '" data-stafftrack-gk-empty-face>'
				. '<span class="stafftrack-gk-face__glyph ui-icon-set --o-person"></span></span>';
		}

		return '<span class="' . $class . '"'
			. ' style="background-image: url(\'' . htmlspecialcharsbx(\CUtil::JSEscape($photo)) . '\')"></span>';
	}
}
