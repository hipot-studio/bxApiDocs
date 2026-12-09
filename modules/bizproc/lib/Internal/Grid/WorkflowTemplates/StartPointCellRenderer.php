<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Grid\WorkflowTemplates;

/**
 * The cell of the column «START_POINTS» of the catalogue of the templates (SDD-backend C1): every start point
 * of the template as an item, in the order given, or the neutral value. The texts are escaped here and only
 * here. The items beyond the limit are drawn hidden, so the cell does not shift when the script loads; the client
 * only adds the link «ещё N» that shows the hidden items in a popup, without rebuilding the items of the cell.
 */
final class StartPointCellRenderer
{
	/** The only source of the limit: the client takes the rest of the items by the attribute «hidden». */
	public const VISIBLE_POINTS = 3;

	private const BLOCK = 'bizproc-template-processes-start-points';

	/**
	 * @param list<string> $labels The labels of the start points in the order of the display, not escaped.
	 * @param string $emptyText The neutral value of a template without start points, not escaped.
	 */
	public static function render(int $templateId, array $labels, string $emptyText): string
	{
		$items = '';
		$count = 0;
		foreach ($labels as $label)
		{
			if (is_scalar($label) && (string)$label !== '')
			{
				$hidden = $count >= self::VISIBLE_POINTS ? ' hidden' : '';
				$items .= '<li class="' . self::BLOCK . '__item" data-role="point"' . $hidden . '>'
					. htmlspecialcharsbx((string)$label)
					. '</li>'
				;
				$count++;
			}
		}

		$attributes = 'class="' . self::BLOCK . '" data-testid="' . self::BLOCK . '"'
			. ' data-template-id="' . $templateId . '"'
		;

		if ($items === '')
		{
			return '<div ' . $attributes . ' data-empty="Y">'
				. '<span class="' . self::BLOCK . '__empty">' . htmlspecialcharsbx($emptyText) . '</span>'
				. '</div>'
			;
		}

		return '<div ' . $attributes . '><ul class="' . self::BLOCK . '__list">' . $items . '</ul></div>';
	}
}
