<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Provider\Params\FullReport;

use Bitrix\Main\ArgumentException;

/**
 * Condition on a bound of the report period itself: DATE_FROM or DATE_TO is compared with the value as is,
 * unlike the dateFrom and dateTo window of the filter that selects the reports overlapping the window.
 * The between operator includes both values.
 */
final class PeriodBound
{
	public const OPERATOR_BETWEEN = 'between';

	private const FIELDS = [
		FieldsEnum::DateFrom,
		FieldsEnum::DateTo,
	];

	private const OPERATORS = ['=', '>', '>=', '<', '<=', self::OPERATOR_BETWEEN];

	/**
	 * @throws ArgumentException
	 */
	public function __construct(
		public readonly FieldsEnum $field,
		public readonly string $operator,
		public readonly int $value,
		public readonly ?int $valueTo = null,
	)
	{
		if (!in_array($this->field, self::FIELDS, true))
		{
			throw new ArgumentException("Field `{$this->field->value}` is not a bound of the report period", 'field');
		}

		if (!in_array($this->operator, self::OPERATORS, true))
		{
			throw new ArgumentException("Operator `{$this->operator}` is not supported", 'operator');
		}

		if ($this->operator === self::OPERATOR_BETWEEN && $this->valueTo === null)
		{
			throw new ArgumentException('Operator `between` requires the upper value', 'valueTo');
		}
	}
}
