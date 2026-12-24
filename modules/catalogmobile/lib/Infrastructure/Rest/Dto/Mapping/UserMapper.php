<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto\Mapping;

use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\UserDto;
use Bitrix\Rest\V3\Dto\DtoCollection;

/**
 * Maps the fields of a user onto the transport shape of an employee.
 *
 * Reached through the nested mapping of the layer, so that a list naming an employee does not have to
 * repeat how the fields of a user are laid out.
 *
 * @see UserDto for the keys expected of an item: ID, NAME, LAST_NAME, SECOND_NAME, PERSONAL_PHOTO.
 */
final class UserMapper extends AbstractSelectiveMapper
{
	public function mapCollection(array $items, array $fields = []): DtoCollection
	{
		$collection = new DtoCollection(UserDto::class);
		foreach ($items as $item)
		{
			$collection->add($this->mapUser(is_array($item) ? $item : [], $fields));
		}

		return $collection;
	}

	private function mapUser(array $user, array $fields): UserDto
	{
		$dto = new UserDto();

		$this->assign($dto, 'id', $fields, static fn(): ?int => self::toNullableInt($user['ID'] ?? null));
		$this->assign($dto, 'name', $fields, static fn(): ?string => self::toNullableString($user['NAME'] ?? null));
		$this->assign($dto, 'lastName', $fields, static fn(): ?string => self::toNullableString($user['LAST_NAME'] ?? null));
		$this->assign($dto, 'secondName', $fields, static fn(): ?string => self::toNullableString($user['SECOND_NAME'] ?? null));
		$this->assign($dto, 'photoId', $fields, static fn(): ?int => self::toNullableInt($user['PERSONAL_PHOTO'] ?? null));

		return $dto;
	}
}
