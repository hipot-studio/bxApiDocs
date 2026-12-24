<?php

declare(strict_types = 1);

namespace Bitrix\CrmMobile\Controller;

use Bitrix\CrmMobile\Controller\BaseJson;
use Bitrix\Mobile\Trait\PublicErrorsTrait;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Engine\ActionFilter\CheckReadPermission;
use Bitrix\Crm\Engine\ActionFilter\CheckWritePermission;
use Bitrix\Crm\Item;
use Bitrix\Crm\Multifield\Collection;
use Bitrix\Crm\Multifield\Type;
use Bitrix\Crm\Multifield\Value;
use Bitrix\Crm\Multifield\ValueExtra;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Public\Entity\Dictionary\CommunicationChannel;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\CrmMobile\Integration\Crm\MultifieldDefaults;
use Bitrix\CrmMobile\SystemField\UnavailableFieldFilter;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Engine\ActionFilter;

Loader::requireModule('crm');

class MultiField extends BaseJson
{
	use PrimaryAutoWiredEntity;
	use PublicErrorsTrait;

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new ActionFilter\Scope(ActionFilter\Scope::NOT_REST),
			new CheckWritePermission(),
		];
	}

	public function saveAction(Item $entity, array $values): ?array
	{
		$values = $this->prepareFmData($values);
		if (empty($values))
		{
			$errors = $this->markErrorsAsPublic([new Error(Loc::getMessage('MCRM_MULTIFIELD_EMPTY_VALUES') ?? '')]);
			$this->addErrors($errors);

			return null;
		}

		foreach ($values as $fmType => $fmData)
		{
			$value = $fmData['value'] ?? '';
			$type = $fmData['type'] ?? $this->getDefaultValueType($entity, $fmType);
			$countryCode = null;

			if ($fmType === Type\Phone::ID)
			{
				$countryCode = $value['countryCode'] ?? null;
				$value = $value['phoneNumber'] ?? '';
			}

			$fmValue = (new Value())
				->setTypeId($fmType)
				->setValueType($type)
				->setValue($value)
			;

			if ($countryCode !== null)
			{
				$fmValue->setValueExtra(
					(new ValueExtra())->setCountryCode($countryCode)
				);
			}

			$entity->setFm($entity->getFm()->add($fmValue));
		}

		$factory = Container::getInstance()->getFactory($entity->getEntityTypeId());
		if (!$factory)
		{
			$errors = $this->markErrorsAsPublic([
				ErrorCode::getEntityTypeNotSupportedError($entity->getEntityTypeId()),
			]);
			$this->addErrors($errors);

			return null;
		}

		$operation = $factory
			->getUpdateOperation($entity)
			->launch()
		;

		if (!$operation->isSuccess())
		{
			$errors = $this->markErrorsAsPublic($operation->getErrors());
			$this->addErrors($errors);

			return null;
		}

		return $this->getVisibleMultifields($entity)->toArray();
	}

	/**
	 * The answer leaves out the types closed to the reader; what was written stays written.
	 */
	private function getVisibleMultifields(Item $entity): Collection
	{
		$categoryId = $entity->isCategoriesSupported() ? $entity->getCategoryId() : null;
		$unavailableFieldFilter = new UnavailableFieldFilter(
			$entity->getEntityTypeId(),
			Container::getInstance()->getContext()->getUserId(),
			$categoryId,
		);

		$itemData = $unavailableFieldFilter->filterItemData([
			Item::FIELD_NAME_CATEGORY_ID => $categoryId,
			Item::FIELD_NAME_FM => $entity->getFm(),
		]);

		return $itemData[Item::FIELD_NAME_FM];
	}

	public function getDefaultsAction(Item $entity): array
	{
		$result = [];
		foreach ([CommunicationChannel::Phone, CommunicationChannel::Email] as $channel)
		{
			$result[$channel->value] = $this->getDefaultValueType($entity, $channel->value);
		}

		return $result;
	}

	private function getDefaultValueType(Item $entity, string $fieldName): string
	{
		$fallback = \CCrmFieldMulti::GetDefaultValueType($fieldName);
		try
		{
			$channel = CommunicationChannel::from($fieldName);
		}
		catch (\ValueError)
		{
			return $fallback;
		}

		$config = (new MultifieldDefaults())->getConfig(
			new EntityType($entity->getEntityTypeId()),
			$channel,
		);

		return $config['defaultValueType'] ?? $fallback;
	}

	private function prepareFmData(array $values): array
	{
		$fmData = [];

		foreach ($values as $fmType => $fmValue)
		{
			if (\CCrmFieldMulti::IsSupportedType($fmType))
			{
				$value = $fmValue['value'] ?? null;

				if ($value !== null && $value !== '')
				{
					$fmData[$fmType] = $fmValue;
				}
			}
		}

		return $fmData;
	}
}
