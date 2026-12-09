<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Catalog\Infrastructure\Rest\Dto\ProductPropertyAvailableFeatureDto;

/**
 * Maps feature descriptions produced by PropertyFeature::getPropertyFeatureList() to
 * ProductPropertyAvailableFeatureDto, keeping the order the domain returned them in.
 */
final class ProductPropertyAvailableFeatureMapper extends AbstractProductPropertyMapper
{
	/** DTO property => description key. */
	private const COLUMNS = [
		'moduleId' => 'MODULE_ID',
		'featureId' => 'FEATURE_ID',
		'featureName' => 'FEATURE_NAME',
	];

	protected function getDtoClass(): string
	{
		return ProductPropertyAvailableFeatureDto::class;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<string>|array<string, mixed> $fields
	 */
	protected function mapItem(array $row, array $fields, bool $emptyFields): ProductPropertyAvailableFeatureDto
	{
		$dto = new ProductPropertyAvailableFeatureDto();

		foreach (self::COLUMNS as $property => $column)
		{
			if ($this->shouldMap($property, $fields, $emptyFields) && array_key_exists($column, $row))
			{
				$value = $row[$column];
				$dto->{$property} = $value === null ? null : (string)$value;
			}
		}

		return $dto;
	}
}
