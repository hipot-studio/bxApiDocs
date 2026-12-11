<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Entity\Binding;

final readonly class Binding
{
	/**
	 * Exposes a saved binding with its original identifiers and dates.
	 *
	 * @param int $id
	 * @param Configuration $configuration
	 * @param \DateTimeImmutable $createdAt
	 * @param \DateTimeImmutable $updatedAt
	 */
	public function __construct(
		public int $id,
		public Configuration $configuration,
		public \DateTimeImmutable $createdAt,
		public \DateTimeImmutable $updatedAt,
	)
	{
	}
}
