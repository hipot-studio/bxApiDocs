<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Field\Custom;

use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;

/**
 * A custom field of a CRM entity is addressed either by its numeric ID or by its code (`UF_...`).
 * The code is looked for among the fields of the entity of the route only.
 */
final class CustomFieldReference
{
	public const CODE_PREFIX = 'UF_';

	private const EXPECTED_TYPE = 'integer or string starting with ' . self::CODE_PREFIX;

	/**
	 * The standard `id` of a request arrives as a string whatever JSON type it had, so a numeric one is the ID
	 * and is cast exactly as before the code was supported.
	 *
	 * @throws InvalidRequestFieldTypeException when the value is neither numeric nor a code
	 */
	public static function fromRequestId(mixed $id, string $parameter = 'id'): int|string
	{
		if (is_int($id))
		{
			return $id;
		}

		if (is_string($id) && is_numeric($id))
		{
			return (int)$id;
		}

		return self::toCode($id, $parameter);
	}

	/**
	 * @throws InvalidRequestFieldTypeException when the value is not a string starting with the code prefix
	 */
	public static function toCode(mixed $value, string $parameter): string
	{
		if (!is_string($value) || !str_starts_with($value, self::CODE_PREFIX))
		{
			throw new InvalidRequestFieldTypeException($parameter, self::EXPECTED_TYPE);
		}

		return $value;
	}
}
