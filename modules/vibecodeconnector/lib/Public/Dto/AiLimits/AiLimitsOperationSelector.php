<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Dto\AiLimits;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Validation\Rule\RegExp;
use Bitrix\Vibecodeconnector\Internal\Validation\AiLimits\Rule\OperationSelector;

final class AiLimitsOperationSelector
{
	#[RegExp('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i')]
	private readonly mixed $selectedId;

	private function __construct(
		#[OperationSelector]
		private readonly array $parameters,
	)
	{
		$this->selectedId = $parameters['operationId'] ?? $parameters['requestId'] ?? null;
	}

	public static function fromArray(array $parameters): self
	{
		$selector = new self($parameters);
		if (!ServiceLocator::getInstance()->get('main.validation.service')->validate($selector)->isSuccess())
		{
			throw new ArgumentException('BAD_PARAMS');
		}

		$snapshot = [];
		foreach ($parameters as $key => $value)
		{
			$snapshot[$key] = $value;
		}

		return new self($snapshot);
	}

	public function toArray(): array
	{
		return $this->parameters;
	}
}
