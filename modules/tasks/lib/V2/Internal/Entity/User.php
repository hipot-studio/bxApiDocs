<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Entity;

use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Tasks\V2\Internal\Entity\Trait\MapTypeTrait;
use Bitrix\Tasks\V2\Internal\Entity\User\Gender;
use Bitrix\Tasks\V2\Internal\Entity\User\Type;

class User extends AbstractEntity
{
	use MapTypeTrait;

	public function __construct(
		#[PositiveNumber]
		public readonly ?int $id = null,
		public readonly ?string $name = null,
		public readonly null|string|bool $role = null, // role depends on context
		public readonly ?Type $type = null,
		public readonly ?File $image = null,
		public readonly ?Gender $gender = null,
		public readonly ?string $email = null,
		public readonly ?string $externalAuthId = null,
		public readonly ?array $rights = null,
		public readonly ?string $lastName = null,
		public readonly ?bool $isDeleted = null,
	)
	{

	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getGender(): Gender
	{
		return $this->gender ?? Gender::Male;
	}

	public static function mapFromArray(array $props): static
	{
		return new static(
			id: static::mapInteger($props, 'id'),
			isDeleted: static::mapBool($props, 'isDeleted'),
			name: static::mapString($props, 'name'),
			role: static::mapString($props, 'role') ?? self::mapBool($props, 'role'),
			type: static::mapBackedEnum($props, 'type', Type::class),
			image: static::mapEntity($props, 'image', File::class),
			gender: static::mapBackedEnum($props, 'gender', Gender::class),
			email: static::mapString($props, 'email'),
			externalAuthId: static::mapString($props, 'externalAuthId'),
			rights: static::mapArray($props, 'rights'),
			lastName: static::mapString($props, 'lastName'),
		);
	}

	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'isDeleted' => $this->isDeleted,
			'name' => $this->name,
			'role' => $this->role,
			'type' => $this->type,
			'image' => $this->image?->toArray(),
			'gender' => $this->gender?->value,
			'email' => $this->email,
			'externalAuthId' => $this->externalAuthId,
			'rights' => $this->rights,
			'lastName' => $this->lastName,
		];
	}
}
