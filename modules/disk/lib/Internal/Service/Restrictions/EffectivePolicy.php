<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Restrictions;

/**
 * Format policy one user writes under: the global rule.
 */
final readonly class EffectivePolicy
{
	/**
	 * @param array<string, true> $extensionMap Restricted extensions as a map to look up by.
	 * @param bool $blockNoExtension Whether files without an extension are restricted.
	 * @param int $changedAt Last moment the policy of the user may have changed, for session amnesty.
	 */
	public function __construct(
		public array $extensionMap,
		public bool $blockNoExtension,
		public int $changedAt,
	)
	{
	}

	public function isEmpty(): bool
	{
		return $this->extensionMap === [] && !$this->blockNoExtension;
	}
}
