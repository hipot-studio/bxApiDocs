<?php

namespace Bitrix\Crm\Component\EntityList\ParentField;

/**
 * Icon of a parent relation in the header of a list: a grey circle with the initials of the type title.
 */
final class RelationIcon
{
	/**
	 * Initials as ui.avatar builds them from a title (see #getInitialsFromTitle in ui/avatar/src/avatar-base.ts).
	 */
	public static function getInitials(string $title): string
	{
		$words = preg_split('/[\s,]+/u', $title, -1, PREG_SPLIT_NO_EMPTY);
		if (!is_array($words))
		{
			return '';
		}

		$initials = '';
		$count = 0;
		foreach ($words as $word)
		{
			if (!preg_match('/^[\p{L}\p{N}]/u', $word))
			{
				continue;
			}

			$initials .= mb_substr($word, 0, 1);
			if (++$count === 2)
			{
				break;
			}
		}

		return mb_strtoupper($initials);
	}

	public static function getIconUrl(string $initials): string
	{
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 18 18">'
			. '<circle cx="9" cy="9" r="9" fill="#80868E" fill-opacity="0.7"/>'
		;
		if ($initials !== '')
		{
			$fontSize = mb_strlen($initials) > 1 ? '7.5' : '9';
			$svg .= '<text x="9" y="9" dy="0.35em" text-anchor="middle" fill="#fff" font-family="Arial,sans-serif"'
				. ' font-weight="600" font-size="' . $fontSize . '">' . htmlspecialcharsbx($initials) . '</text>'
			;
		}
		$svg .= '</svg>';

		return 'data:image/svg+xml;charset=utf-8,' . rawurlencode($svg);
	}
}
