<?php

namespace Bitrix\Sign\Item\Document\Wizard;

use Bitrix\Main;
use Bitrix\Sign\Type\Member\EntityType;

final class HandOutCompanyContext
{
	private function __construct(
		public readonly int $companyId,
		public readonly int $representativeId,
		public readonly string $representativeType,
		public readonly int $party,
	)
	{
	}

	public static function fromRequest(Main\Request $request): ?self
	{
		$payload = $request->getValues();
		if ($request instanceof Main\HttpRequest)
		{
			$payload = array_replace($payload, $request->getJsonList()->getValues());
		}

		return array_key_exists('companyContext', $payload) ? self::fromArray($payload['companyContext']) : null;
	}

	public static function fromArray(mixed $payload): self
	{
		$fields = ['companyId', 'representativeId', 'representativeType', 'party'];
		if (!is_array($payload) || count($payload) !== count($fields) || array_diff($fields, array_keys($payload)))
		{
			throw new Main\ArgumentException('Invalid company context');
		}
		foreach (['companyId', 'representativeId', 'party'] as $field)
		{
			if (!is_int($payload[$field]) || $payload[$field] < 1)
			{
				throw new Main\ArgumentException('Invalid company context');
			}
		}
		if (!in_array($payload['representativeType'], ['user', 'structure-node-role'], true))
		{
			throw new Main\ArgumentException('Invalid company context');
		}

		return new self($payload['companyId'], $payload['representativeId'],
			$payload['representativeType'], $payload['party']);
	}

	public function memberEntityType(): string
	{
		return $this->representativeType === 'user' ? EntityType::COMPANY : EntityType::ROLE;
	}
}
