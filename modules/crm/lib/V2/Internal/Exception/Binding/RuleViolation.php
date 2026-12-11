<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Exception\Binding;

final class RuleViolation extends \DomainException
{
	public function __construct(private readonly string $errorCode, private readonly array $parameters = [])
	{
		parent::__construct($errorCode);
	}

	public function getErrorCode(): string
	{
		return $this->errorCode;
	}

	public function getParameters(): array
	{
		return $this->parameters;
	}
}
