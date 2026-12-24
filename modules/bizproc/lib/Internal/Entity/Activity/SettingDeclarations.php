<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity;

/**
 * The declarations of a property of an activity map that tie it to other settings: `Visibility`, `Depends`
 * and `RequiredWhen`.
 */
final readonly class SettingDeclarations
{
	private function __construct(
		public ?SettingVisibility $visibility,
		public SettingDepends|SettingDependsCases|null $depends,
		public ?SettingRequiredWhen $requiredWhen,
		public bool $hasRequiredWhen,
	) {}

	/**
	 * Builds the declarations of a property of a map; a missing or broken declaration is null.
	 * `Depends` holding `When` is the single form, otherwise it is the form with `Cases`.
	 * The presence of `RequiredWhen` is told apart from its build: a present but broken one is null with the key
	 * marked present.
	 */
	public static function fromProperty(array $property): self
	{
		$visibility = $property['Visibility'] ?? null;
		$depends = $property['Depends'] ?? null;
		$requiredWhen = $property['RequiredWhen'] ?? null;

		return new self(
			is_array($visibility) ? SettingVisibility::fromArray($visibility) : null,
			is_array($depends) ? self::buildDepends($depends) : null,
			is_array($requiredWhen) ? SettingRequiredWhen::fromArray($requiredWhen) : null,
			array_key_exists('RequiredWhen', $property),
		);
	}

	private static function buildDepends(array $depends): SettingDepends|SettingDependsCases|null
	{
		return array_key_exists('When', $depends)
			? SettingDepends::fromArray($depends)
			: SettingDependsCases::fromArray($depends)
		;
	}
}
