<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Validation\AiLimits\Rule;

use Attribute;
use Bitrix\Main\Validation\Rule\AbstractPropertyValidationAttribute;
use Bitrix\Vibecodeconnector\Internal\Validation\AiLimits\Validator\OperationSelectorValidator;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class OperationSelector extends AbstractPropertyValidationAttribute
{
	protected function getValidators(): array
	{
		return [new OperationSelectorValidator()];
	}
}
