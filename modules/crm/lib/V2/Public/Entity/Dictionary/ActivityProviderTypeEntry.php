<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Entity\Dictionary;

/**
 * A kind of activity a provider offers: the value of PROVIDER_TYPE_ID it is stored under, its name in the
 * language of the answer and the names to show for each direction of an activity of this kind.
 *
 * The directions are keyed by `incoming`, `outgoing` and `undefined`; a kind that has no direction has none
 * of them. A name the provider does not carry is an empty string, which is not an error.
 */
final readonly class ActivityProviderTypeEntry
{
	/**
	 * @param array<'incoming'|'outgoing'|'undefined', string> $directions
	 */
	public function __construct(
		private string $providerTypeId,
		private string $name,
		private array $directions,
	)
	{
	}

	public function getProviderTypeId(): string
	{
		return $this->providerTypeId;
	}

	public function getName(): string
	{
		return $this->name;
	}

	/**
	 * @return array<'incoming'|'outgoing'|'undefined', string>
	 */
	public function getDirections(): array
	{
		return $this->directions;
	}
}
