<?php

namespace Bitrix\BIConnector\Internal\Services\RowRule;

use Bitrix\Main\Localization\Loc;

/**
 * Tells a row rule in one line: the field and the values it lets through.
 */
final class RowRuleTextBuilder
{
	/**
	 * @param array $rule The model of the API: `fieldName`, `fieldCode`, `values` with `title` and `value` or `code`.
	 *
	 * @return string Not escaped.
	 */
	public function build(array $rule): string
	{
		$fieldName = is_string($rule['fieldName'] ?? null) ? $rule['fieldName'] : '';
		$field = $fieldName !== '' ? $fieldName : (string)($rule['fieldCode'] ?? '');

		$values = [];
		foreach (is_array($rule['values'] ?? null) ? $rule['values'] : [] as $value)
		{
			if (is_array($value))
			{
				$values[] = $this->getValueText($value);
			}
		}

		// The condition is not named: one value or a list, the rule lets through the rows with any of them.
		return (string)Loc::getMessage('BICONNECTOR_ROW_RULE_TEXT', [
			'#FIELD#' => $field,
			'#VALUES#' => implode(', ', $values),
		]);
	}

	private function getValueText(array $value): string
	{
		foreach (['title', 'value', 'code'] as $key)
		{
			if (isset($value[$key]) && is_scalar($value[$key]) && (string)$value[$key] !== '')
			{
				return (string)$value[$key];
			}
		}

		return '';
	}
}
