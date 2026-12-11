<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\ProductProperty;

use Bitrix\Main\Loader;

final class GridFilter
{
	private const FLAGS = ['ACTIVE', 'FILTRABLE', 'IS_REQUIRED', 'MULTIPLE'];
	private const BASE_TYPES = ['S', 'N', 'L', 'F', 'E', 'G'];
	private const SORT_FIELDS = ['ID', 'NAME', 'SORT', 'ACTIVE', 'FILTRABLE'];

	public function normalize(array $gridFilter): array
	{
		foreach ($gridFilter as $field => $value)
		{
			if (!in_array($field, ['NAME', 'XML_ID', 'PROPERTY_TYPE', ...self::FLAGS], true))
			{
				throw new \InvalidArgumentException('Unsupported product property filter field');
			}
			if (!is_string($value))
			{
				throw new \InvalidArgumentException('Invalid product property filter value');
			}
		}

		$filter = [];
		foreach (['NAME', 'XML_ID'] as $field)
		{
			if (isset($gridFilter[$field]) && is_string($gridFilter[$field]) && $gridFilter[$field] !== '')
			{
				$filter[$field] = $gridFilter[$field];
			}
		}

		foreach (self::FLAGS as $field)
		{
			if (isset($gridFilter[$field]) && !in_array($gridFilter[$field], ['', 'Y', 'N'], true))
			{
				throw new \InvalidArgumentException('Invalid product property flag');
			}
			if (isset($gridFilter[$field]) && in_array($gridFilter[$field], ['Y', 'N'], true))
			{
				$filter[$field] = $gridFilter[$field];
			}
		}

		$type = $gridFilter['PROPERTY_TYPE'] ?? null;
		if ($type === null || $type === '')
		{
			return $filter;
		}

		if (in_array($type, self::BASE_TYPES, true))
		{
			$filter['PROPERTY_TYPE'] = $type;
			return $filter;
		}

		if (!str_contains($type, ':'))
		{
			throw new \InvalidArgumentException('Invalid product property type');
		}

		[$baseType, $userType] = explode(':', $type, 2);
		if (!in_array($baseType, self::BASE_TYPES, true) || $userType === '')
		{
			throw new \InvalidArgumentException('Invalid product property type');
		}

		Loader::requireModule('iblock');
		$allowed = \CCrmProductPropsHelper::GetPropsTypesByOperations(false, 'edit');
		if (isset($allowed[$userType]) && $allowed[$userType]['PROPERTY_TYPE'] === $baseType)
		{
			$filter['PROPERTY_TYPE'] = $baseType;
			$filter['USER_TYPE'] = $userType;
			return $filter;
		}

		throw new \InvalidArgumentException('Unsupported product property user type');
	}

	public function order(array $gridSort): array
	{
		foreach ($gridSort as $field => $direction)
		{
			if (
				!is_string($field)
				|| !is_string($direction)
				|| !in_array(strtoupper($field), self::SORT_FIELDS, true)
				|| !in_array(strtoupper($direction), ['ASC', 'DESC'], true)
			)
			{
				throw new \InvalidArgumentException('Invalid product property sort');
			}
		}

		foreach ($gridSort as $field => $direction)
		{
			$field = strtoupper((string)$field);
			$direction = strtoupper((string)$direction);

			if ($field === 'ID')
			{
				return ['ID' => $direction];
			}

			return [$field => $direction, 'ID' => $direction];
		}

		return ['SORT' => 'ASC', 'ID' => 'ASC'];
	}
}
