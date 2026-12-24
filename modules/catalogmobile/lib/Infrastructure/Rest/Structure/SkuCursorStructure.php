<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Structure;

use Bitrix\Rest\V3\Exception\InvalidPaginationException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\Structure;

/**
 * Cursor of the listing of trade offers, in the shape the listing itself gives back: {field, value}.
 *
 * Not {@see \Bitrix\Rest\V3\Structure\CursorStructure}: that one demands the value in the type of the
 * field, an integer here, while the answer hands the value out as a string, so a caller repeating what
 * it was given would be refused. This one takes the value as the answer writes it. The page size stays
 * with the contract rather than with the caller, so a limit in the cursor has nothing to set here.
 */
final class SkuCursorStructure extends Structure
{
	public const FIELD = 'id';

	private function __construct(private readonly int $lastId)
	{
	}

	public static function create(mixed $value, ?string $dtoClass = null, ?Request $request = null): self
	{
		if (!is_array($value))
		{
			throw new InvalidPaginationException($value);
		}

		$field = $value['field'] ?? null;
		if ($field === null || $field === '')
		{
			throw new RequiredFieldInRequestException('cursor.field');
		}

		if ($field !== self::FIELD)
		{
			throw new InvalidPaginationException(['field' => $field]);
		}

		$lastId = $value['value'] ?? null;
		if ($lastId === null || $lastId === '')
		{
			throw new RequiredFieldInRequestException('cursor.value');
		}

		$isWholeNumber =
			(is_int($lastId) || is_string($lastId))
			&& preg_match('/^\d+$/', (string)$lastId) === 1
		;
		if (!$isWholeNumber || (int)$lastId <= 0)
		{
			throw new InvalidPaginationException(['value' => $lastId]);
		}

		return new self((int)$lastId);
	}

	/**
	 * Id of the last offer the caller was given: the next page starts past it.
	 */
	public function getLastId(): int
	{
		return $this->lastId;
	}
}
