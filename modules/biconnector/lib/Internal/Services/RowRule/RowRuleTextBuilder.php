<?php

namespace Bitrix\BIConnector\Internal\Services\RowRule;

use Bitrix\Main\Localization\Loc;

/**
 * Tells a row rule in one line: the field and the values it lets through.
 */
final class RowRuleTextBuilder
{
	/**
	 * @param array $rule The model of the API: `fieldName`, `fieldCode`, `operator`, `values` with `title`
	 *     and `value` or `code`.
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

		$operator = $rule['operator'] ?? null;
		if ($operator !== RuleValueCanonizer::OPERATOR_IN && $operator !== RuleValueCanonizer::OPERATOR_EQUAL)
		{
			// the same choice the presenter makes
			$operator = count($values) === 1 ? RuleValueCanonizer::OPERATOR_EQUAL : RuleValueCanonizer::OPERATOR_IN;
		}

		if ($operator === RuleValueCanonizer::OPERATOR_EQUAL)
		{
			return (string)Loc::getMessage('BICONNECTOR_ROW_RULE_TEXT_EQUAL', [
				'#FIELD#' => $field,
				'#VALUE#' => implode(', ', $values),
			]);
		}

		return (string)Loc::getMessage('BICONNECTOR_ROW_RULE_TEXT_IN', [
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
