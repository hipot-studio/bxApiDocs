<?php

namespace Bitrix\Location\Controller;

use Bitrix\Location\Common\LanguageIdCheckTrait;
use Bitrix\Location\Controller\ActionFilter\WritePreFilters;
use Bitrix\Location\Entity\Address\Converter\ArrayConverter;
use Bitrix\Location\Infrastructure\Service\ErrorService;
use Bitrix\Location\Service;
use Bitrix\Main\ArgumentTypeException;

/**
 * Class Address
 * @package Bitrix\Location\Controller
 * Facade
 */
class Address extends \Bitrix\Main\Engine\Controller
{
	use LanguageIdCheckTrait;

	protected function init()
	{
		parent::init();
		ErrorService::getInstance()->setThrowExceptionOnError(true);
	}

	protected function getDefaultPreFilters()
	{
		return WritePreFilters::create();
	}

	/**
	 * @param int $addressId
	 * @return array|null
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function findById(int $addressId): array
	{
		$result = null;

		if($address = Service\AddressService::getInstance()->findById($addressId))
		{
			$result = ArrayConverter::convertToArray($address);
		}

		return $result;
	}

	/**
	 * @param \Bitrix\Location\Entity\Address[] $collection
	 * @return array
	 */
	protected function createArrayFromAddressCollection(array $collection): array
	{
		$result = [];

		foreach ($collection as $address)
		{
			$result[] = ArrayConverter::convertToArray($address);
		}

		return $result;
	}

	/**
	 * @param array $address
	 * @return array
	 * @throws ArgumentTypeException
	 */
	public static function saveAction(array $address): array
	{
		self::assertAddressShape($address);

		$entity = ArrayConverter::convertFromArray($address);
		$result = $entity->save();

		return [
			'isSuccess' => $result->isSuccess(),
			'errors' => $result->getErrorMessages(),
			'address' => ArrayConverter::convertToArray($entity)
		];
	}

	/**
	 * @param int $addressId
	 * @return \Bitrix\Main\ORM\Data\DeleteResult
	 * @throws \Exception
	 */
	public function deleteAction(int $addressId): \Bitrix\Main\ORM\Data\DeleteResult
	{
		return Service\AddressService::getInstance()->delete($addressId);
	}

	/**
	 * Rejects values that ArrayConverter would fail to cast or to index.
	 * Non-array collections stay allowed: the converter skips them.
	 *
	 * @throws ArgumentTypeException
	 */
	private static function assertAddressShape(array $address): void
	{
		self::assertScalarFields($address, ['id', 'latitude', 'longitude', 'languageId'], 'address');

		if (isset($address['fieldCollection']) && is_array($address['fieldCollection']))
		{
			foreach ($address['fieldCollection'] as $type => $value)
			{
				self::assertScalar($value, "address[fieldCollection][{$type}]");
			}
		}

		if (isset($address['links']) && is_array($address['links']))
		{
			foreach ($address['links'] as $index => $link)
			{
				$linkPath = "address[links][{$index}]";
				if (!is_array($link))
				{
					throw new ArgumentTypeException($linkPath, 'array');
				}

				self::assertScalarFields($link, ['entityId', 'entityType'], $linkPath);
			}
		}

		if (isset($address['location']) && is_array($address['location']))
		{
			self::assertLocationShape($address['location']);
		}
	}

	/**
	 * @throws ArgumentTypeException
	 */
	private static function assertLocationShape(array $location): void
	{
		self::assertScalarFields(
			$location,
			['id', 'code', 'externalId', 'sourceCode', 'type', 'name', 'languageId', 'latitude', 'longitude'],
			'address[location]'
		);

		if (isset($location['fieldCollection']) && is_array($location['fieldCollection']))
		{
			foreach ($location['fieldCollection'] as $type => $value)
			{
				$fieldPath = "address[location][fieldCollection][{$type}]";
				if (!is_int($type))
				{
					throw new ArgumentTypeException($fieldPath, 'int');
				}

				self::assertScalar($value, $fieldPath);
			}
		}
	}

	/**
	 * @throws ArgumentTypeException
	 */
	private static function assertScalarFields(array $data, array $keys, string $path): void
	{
		foreach ($keys as $key)
		{
			self::assertScalar($data[$key] ?? null, "{$path}[{$key}]");
		}
	}

	/**
	 * @throws ArgumentTypeException
	 */
	private static function assertScalar(mixed $value, string $path): void
	{
		if ($value !== null && !is_scalar($value))
		{
			throw new ArgumentTypeException($path, 'scalar');
		}
	}
}
