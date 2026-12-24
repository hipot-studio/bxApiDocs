<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\ChainPlan;
use Bitrix\Bizproc\Public\Service\TestRun\ErrorCode;
use Bitrix\Main\Result;

final class FieldLiteralConverter
{
	/**
	 * An empty value is kept as it is: dropped, it would let the form start from the last run.
	 *
	 * @param array<string, array> $properties by the name of the field
	 * @return Result data `values`; the error `INVALID_VALUES` names the refused `fields`
	 */
	public function convert(array $documentType, array $properties, array $values): Result
	{
		$documentService = \CBPRuntime::getRuntime()->getDocumentService();
		$invalidFields = [];
		foreach ($values as $name => $value)
		{
			$property = $properties[$name] ?? null;
			if (!is_array($property))
			{
				$invalidFields[] = (string)$name;

				continue;
			}

			if (\CBPHelper::isEmptyValue($value))
			{
				continue;
			}

			if ($this->containsExpression($value))
			{
				$invalidFields[] = (string)$name;

				continue;
			}

			$baseType = $documentService
				->getFieldTypeObject($documentType, FieldType::normalizeProperty($property))
				?->getBaseType()
			;
			if ($baseType === FieldType::USER_ITERATOR)
			{
				$steps = $this->toChainSteps($value);
				if ($steps === null)
				{
					$invalidFields[] = (string)$name;
				}
				else
				{
					$values[$name] = $steps;
				}

				continue;
			}

			$fieldErrors = [];
			$values[$name] = $documentService->getFieldInputValue(
				$documentType,
				$property,
				$name,
				[$name => $this->toInputValue($baseType, $value)],
				$fieldErrors,
			);
			if ($fieldErrors !== [])
			{
				$invalidFields[] = (string)$name;
			}
		}

		if ($invalidFields !== [])
		{
			return (new Result())->addError(ErrorCode::InvalidValues->createError(['fields' => $invalidFields]));
		}

		return (new Result())->setData(['values' => $values]);
	}

	private function containsExpression(mixed $value): bool
	{
		if (is_array($value))
		{
			return array_filter($value, fn(mixed $item): bool => $this->containsExpression($item)) !== [];
		}

		return is_string($value)
			&& (
				\CBPActivity::isExpression($value)
				|| preg_match(\CBPActivity::ValueInlinePattern, $value) === 1
				|| preg_match(\CBPActivity::CalcInlinePattern, $value) === 1
			)
		;
	}

	/**
	 * The user type reads several users from one line, `user_1,user_2`: a list of them, as the form and the last run
	 * give it, would keep only the first one.
	 */
	private function toInputValue(?string $baseType, mixed $value): mixed
	{
		if (!is_array($value) || !array_is_list($value))
		{
			return $value;
		}

		if ($baseType === FieldType::USER)
		{
			return implode(',', array_filter($value, 'is_string'));
		}

		return $value;
	}

	/**
	 * A pinned chain of employees is a list of `user_N`, a step per employee in the order of choice
	 * (C-USER-ITERATOR-PIN): the single field type would keep only the first of them.
	 *
	 * The node of the task walks no more than {@see ChainPlan::MAX_STEPS} steps, so a longer pin is refused.
	 *
	 * @return list<string>|null null when an element is not an employee or the steps are over the ceiling
	 */
	private function toChainSteps(mixed $value): ?array
	{
		$codes = is_array($value) ? $value : [$value];
		if (count($codes) > ChainPlan::MAX_STEPS)
		{
			return null;
		}

		$steps = [];
		foreach ($codes as $code)
		{
			$code = is_string($code) ? trim($code) : null;
			if ($code === null || preg_match('/^user_\d+$/', $code) !== 1)
			{
				return null;
			}

			$steps[] = $code;
		}

		return $steps;
	}
}
