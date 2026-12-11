<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Structure;

use Bitrix\Main\Error;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\Structure;
use CCrmOwnerType;

/**
 * A parent of an activity named by a request of its bindings: `{"entityTypeId": 2, "entityId": 5}`.
 *
 * Only the shape is checked here: a defined type and a positive identifier. Whether the parent exists and may be
 * changed is decided by the command, so that a missing parent and a hidden one get the same answer.
 *
 * A structure is built without the name of the property it is read into, so {@see self::create()} addresses its
 * refusals to `parent`; a request with parents under other names reads them with {@see self::of()} first.
 */
final class ActivityBindingParentStructure extends Structure
{
	private const DEFAULT_PROPERTY = 'parent';
	private const ENTITY_TYPE_ID = 'entityTypeId';
	private const ENTITY_ID = 'entityId';

	private function __construct(
		private readonly int $entityTypeId,
		private readonly int $entityId,
	)
	{
	}

	/**
	 * @throws RequestValidationException
	 */
	public static function create(mixed $value, string $dtoClass, Request $request): self
	{
		return self::of($value, self::DEFAULT_PROPERTY);
	}

	/**
	 * @param string $property The property of the request the parent is read from: the address of a refusal.
	 * @throws RequestValidationException
	 */
	public static function of(mixed $value, string $property): self
	{
		if (!is_array($value) || array_is_list($value))
		{
			throw new RequestValidationException([
				new Error('The parent must be an object of entityTypeId and entityId.', $property),
			]);
		}

		$entityTypeId = self::readInt($value, $property, self::ENTITY_TYPE_ID);
		if (!CCrmOwnerType::IsDefined($entityTypeId))
		{
			throw new RequestValidationException([
				new Error('The type of the parent is not defined.', "{$property}." . self::ENTITY_TYPE_ID),
			]);
		}

		$entityId = self::readInt($value, $property, self::ENTITY_ID);
		if ($entityId <= 0)
		{
			throw new RequestValidationException([
				new Error('The identifier of the parent must be positive.', "{$property}." . self::ENTITY_ID),
			]);
		}

		return new self($entityTypeId, $entityId);
	}

	public static function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				self::ENTITY_TYPE_ID => ['type' => 'integer'],
				self::ENTITY_ID => ['type' => 'integer', 'minimum' => 1],
			],
			'required' => [self::ENTITY_TYPE_ID, self::ENTITY_ID],
		];
	}

	public function getEntityTypeId(): int
	{
		return $this->entityTypeId;
	}

	public function getEntityId(): int
	{
		return $this->entityId;
	}

	/**
	 * @throws RequestValidationException
	 */
	private static function readInt(array $value, string $property, string $key): int
	{
		$field = "{$property}.{$key}";
		if (!isset($value[$key]))
		{
			throw new RequiredFieldInRequestException($field);
		}
		if (!is_int($value[$key]))
		{
			throw new InvalidRequestFieldTypeException($field, 'integer');
		}

		return $value[$key];
	}
}
