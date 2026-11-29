<?php

namespace Bitrix\Sign\Item\Document\Wizard;

use Bitrix\Main;

final class RunRequest
{
	private function __construct(private readonly array $payload)
	{
	}

	public static function fromArray(array $payload): self
	{
		return new self($payload);
	}

	public static function fromRequest(Main\Request $request): self
	{
		$payload = $request->getValues();
		if ($request instanceof Main\HttpRequest)
		{
			$payload = array_replace($payload, $request->getJsonList()->getValues());
		}

		return new self($payload);
	}

	public function isValid(): bool
	{
		return is_string($this->payload['requestId'] ?? null)
			&& $this->isSelectionList($this->payload['signers'] ?? [])
			&& $this->isSelectionList($this->payload['recipients'] ?? [])
			&& $this->isIntegerList($this->payload['documentIds'] ?? [])
			&& $this->isIntegerList($this->payload['templateIds'] ?? [])
			&& $this->isStringList($this->payload['deliveryMethods'] ?? [])
			&& is_bool($this->payload['excludeRejected'] ?? true)
			&& is_bool($this->payload['includeExcluded'] ?? false)
			&& is_bool($this->payload['enabled'] ?? false);
	}

	public function requestId(): string
	{
		return $this->payload['requestId'];
	}

	public function signers(): array
	{
		return $this->payload['signers'] ?? [];
	}

	public function recipients(): array
	{
		return $this->payload['recipients'] ?? [];
	}

	public function documentIds(): array
	{
		return $this->payload['documentIds'] ?? [];
	}

	public function templateIds(): array
	{
		return $this->payload['templateIds'] ?? [];
	}

	public function deliveryMethods(): array
	{
		return $this->payload['deliveryMethods'] ?? [];
	}

	public function excludeRejected(): bool
	{
		return $this->payload['excludeRejected'] ?? true;
	}

	public function includeExcluded(): bool
	{
		return $this->payload['includeExcluded'] ?? false;
	}

	public function enabled(): bool
	{
		return $this->payload['enabled'] ?? false;
	}

	private function isSelectionList(mixed $selections): bool
	{
		if (!is_array($selections) || !array_is_list($selections))
		{
			return false;
		}
		foreach ($selections as $selection)
		{
			if (
				!is_array($selection)
				|| !is_string($selection['entityType'] ?? null)
				|| (!is_int($selection['entityId'] ?? null) && !is_string($selection['entityId'] ?? null))
			)
			{
				return false;
			}
		}

		return true;
	}

	private function isIntegerList(mixed $values): bool
	{
		if (!is_array($values) || !array_is_list($values))
		{
			return false;
		}
		foreach ($values as $value)
		{
			if (!is_int($value))
			{
				return false;
			}
		}

		return true;
	}

	private function isStringList(mixed $values): bool
	{
		if (!is_array($values) || !array_is_list($values))
		{
			return false;
		}
		foreach ($values as $value)
		{
			if (!is_string($value))
			{
				return false;
			}
		}

		return true;
	}
}
