<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Dto\AiLimits;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Validation\Rule;
use Bitrix\Vibecodeconnector\Internal\Validation\AiLimits\Rule\ResetParameters;
use Bitrix\Vibecodeconnector\Internal\Validation\AiLimits\Validator\ResetOfferValidator;

class ResetRequest
{
	#[Rule\RegExp('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i')]
	protected readonly mixed $requestId;

	final protected function __construct(
		#[ResetParameters]
		protected readonly array $parameters,
	)
	{
		$this->requestId = $parameters['requestId'] ?? null;
	}

	public static function fromArray(array $parameters): static
	{
		$request = new self($parameters);
		if (!ServiceLocator::getInstance()->get('main.validation.service')->validate($request)->isSuccess())
		{
			throw new ArgumentException('BAD_PARAMS');
		}

		$snapshot = [
			'requestId' => strtolower($request->requestId),
			'expectedWindows' => array_values(array_intersect(ResetOfferValidator::WINDOWS, $parameters['expectedWindows'])),
			'expectedRevision' => $parameters['expectedRevision'],
		];
		if (array_key_exists('requestPortalKey', $parameters))
		{
			$snapshot['requestPortalKey'] = $parameters['requestPortalKey'];
		}

		return new static($snapshot);
	}

	public function toArray(): array
	{
		return $this->parameters;
	}
}
