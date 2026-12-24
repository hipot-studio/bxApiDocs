<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\Integration\Crm;

use Bitrix\Crm\V2\Public\Entity\Dictionary\CommunicationChannel;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Provider\Multifield\DefaultPreferenceProvider;

final class MultifieldDefaults
{
	public function getConfig(EntityType $owner, CommunicationChannel $channel): array
	{
		if (!class_exists(DefaultPreferenceProvider::class) || !self::isSupportedOwner($owner))
		{
			return ['defaultValueType' => null, 'allowedValueTypes' => []];
		}

		$provider = new DefaultPreferenceProvider();
		$allowedValueTypes = [];
		foreach ($provider->getAllowedValueTypes($owner, $channel, LANGUAGE_ID) as $type)
		{
			$allowedValueTypes[] = [
				'id' => $type->getId(),
				'title' => $type->getNameShort() ?? $type->getId(),
			];
		}

		return [
			'defaultValueType' => $provider->get($owner, $channel)?->getValueTypeId(),
			'allowedValueTypes' => $allowedValueTypes,
		];
	}

	private static function isSupportedOwner(EntityType $owner): bool
	{
		return in_array(
			$owner->getId(),
			[EntityType::LEAD, EntityType::CONTACT, EntityType::COMPANY],
			true,
		);
	}
}
