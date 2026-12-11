<?php

namespace Bitrix\Crm\Service\Converter;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Context;
use Bitrix\Crm\Service\Converter;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\InvalidOperationException;
use Bitrix\Main\Result;

class Item extends Converter
{
	public function toJson($model, ?array $personPhotos = null): array
	{
		if(!($model instanceof \Bitrix\Crm\Item))
		{
			throw new ArgumentException('model should be an instance of Item');
		}

		return $this->finalizeJson($model, $model->getData(), $personPhotos);
	}

	/**
	 * Same as toJson(), limited to the given common field names; ENTITY_TYPE_ID is always present.
	 *
	 * @param string[] $commonFieldNames
	 */
	public function toJsonForFields(
		\Bitrix\Crm\Item $model,
		array $commonFieldNames,
		?array $personPhotos = null,
	): array
	{
		return $this->finalizeJson($model, $model->getDataForFields($commonFieldNames), $personPhotos);
	}

	/** @return Result Success data is itemId => null|{id, name, type, url}; no authorization state is cached. */
	public function getBatch(array $owners, int $userId): Result
	{
		return Container::getInstance()->getRouter()->getPersonPhotoUrls($userId, $owners);
	}

	private function finalizeJson(\Bitrix\Crm\Item $model, array $data, ?array $personPhotos): array
	{
		$factory = Container::getInstance()->getFactory($model->getEntityTypeId());
		if (!$factory)
		{
			throw new InvalidOperationException('factory for ' . $model->getEntityTypeId() . 'is not found');
		}

		$data = $factory->getFieldsCollection()->removeHiddenValues($data);
		$isPersonPhoto = $factory instanceof \Bitrix\Crm\Service\Factory\Dynamic;
		$isPhotoAvailable = $isPersonPhoto && $factory->isPersonEnabled()
			&& ($factory->getFieldsSettings()['PHOTO']['SETTINGS']['DYNAMIC_PERSON_PHOTO'] ?? false) === true;
		if ($isPersonPhoto && !$isPhotoAvailable)
		{
			unset($data['PHOTO']);
		}

		if (Container::getInstance()->getContext()->getScope() === Context::SCOPE_REST)
		{
			if ($isPhotoAvailable && array_key_exists('PHOTO', $data))
			{
				if ($personPhotos === null)
				{
					$batch = $this->getBatch([[
						'typeId' => $model->getEntityTypeId(), 'itemId' => $model->getId(),
						'categoryId' => (int)$model->getCategoryId(),
					]], Container::getInstance()->getContext()->getUserId());
					$personPhotos = $batch->isSuccess() ? $batch->getData() : [];
				}
				$photo = $personPhotos[$model->getId()] ?? null;
				$data['PHOTO'] = $photo === null ? null : ['ID' => $photo['id'], 'URL' => $photo['url']];
			}
			foreach ($factory->getFieldsCollection() as $field)
			{
				$fieldName = $field->getName();
				$value = $data[$fieldName] ?? null;
				if ($field->isFileUserField() && !$field->isValueEmpty($value))
				{
					$data[$fieldName] = $this->processFile($model, $fieldName);
				}
			}
		}

		$data['ENTITY_TYPE_ID'] = $model->getEntityTypeId();

		$data = $this->prepareData($data);

		return $this->convertKeysToCamelCase($data);
	}

	protected function processFile(\Bitrix\Crm\Item $item, string $fieldName): array
	{
		$result = [];
		$router = Container::getInstance()->getRouter();

		$value = $item->get($fieldName);
		if (is_array($value))
		{
			foreach ($value as $key => $fileId)
			{
				$result[$key] = [
					'ID' => $fileId,
					'URL' => $router->getFileUrl(
						$item->getEntityTypeId(),
						$item->getId(),
						$fieldName,
						$fileId
					),
				];
			}
		}
		else
		{
			$result = [
				'ID' => $value,
				'URL' => $router->getFileUrl(
					$item->getEntityTypeId(),
					$item->getId(),
					$fieldName,
					$value
				),
			];
		}

		return $result;
	}
}
