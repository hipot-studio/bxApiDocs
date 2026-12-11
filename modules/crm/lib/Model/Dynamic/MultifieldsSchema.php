<?php

namespace Bitrix\Crm\Model\Dynamic;

use Bitrix\Crm\Service\Container;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;

class MultifieldsSchema
{
	private const MODULE_ID = 'crm';
	private const MULTIFIELDS_READINESS_OPTION_PREFIX = '~multifields_columns_alter_success_';
	private const PERSON_READINESS_OPTION_PREFIX = '~person_fields_columns_alter_success_';

	public static function getInstance(): static
	{
		$code = Container::getIdentifierByClassName(static::class);
		$serviceLocator = ServiceLocator::getInstance();

		if (!$serviceLocator->has($code))
		{
			$serviceLocator->addInstance($code, new static());
		}

		return $serviceLocator->get($code);
	}

	public function isReady(int $entityTypeId): bool
	{
		return Option::get(self::MODULE_ID, self::MULTIFIELDS_READINESS_OPTION_PREFIX . $entityTypeId, 'Y') !== 'N';
	}

	public function isPersonReady(int $entityTypeId): bool
	{
		return $this->isReady($entityTypeId)
			&& Option::get(self::MODULE_ID, self::PERSON_READINESS_OPTION_PREFIX . $entityTypeId, 'Y') !== 'N';
	}
}
