<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Entity\Dictionary;

/**
 * An activity provider as the dictionary describes it: the value of PROVIDER_ID its activities carry, its
 * name in the language of the answer, whether it applies on this portal and whether its feature is on, the
 * kinds of activity it offers and the one stored when a caller names none.
 *
 * Being available and being active are two independent facts: an unavailable provider is still described,
 * and an available one may be inactive.
 *
 * The capabilities are codes of a closed list - `calendar`, `completion`, `ping`, `badge`, `timeline` - in
 * that order; a capability without a code is not listed. A name the provider does not carry is an empty
 * string, which is not an error.
 */
final readonly class ActivityProviderEntry
{
	/**
	 * @param list<ActivityProviderTypeEntry> $types
	 * @param list<string> $capabilities
	 */
	public function __construct(
		private string $id,
		private string $name,
		private bool $isAvailable,
		private bool $isActive,
		private array $types,
		private ?string $defaultTypeId,
		private array $capabilities,
	)
	{
	}

	public function getId(): string
	{
		return $this->id;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function isAvailable(): bool
	{
		return $this->isAvailable;
	}

	public function isActive(): bool
	{
		return $this->isActive;
	}

	/**
	 * @return list<ActivityProviderTypeEntry>
	 */
	public function getTypes(): array
	{
		return $this->types;
	}

	/**
	 * The value of PROVIDER_TYPE_ID stored when a caller names none, or null when the provider has no default.
	 */
	public function getDefaultTypeId(): ?string
	{
		return $this->defaultTypeId;
	}

	/**
	 * @return list<string>
	 */
	public function getCapabilities(): array
	{
		return $this->capabilities;
	}
}
