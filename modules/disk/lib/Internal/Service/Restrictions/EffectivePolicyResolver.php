<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Restrictions;

use Bitrix\Disk\Driver;
use Bitrix\Main\Config\Option;

/**
 * Works out the format policy of the user performing a write: the global rule, whoever writes.
 *
 * One resolver serves the whole hit and keeps the policy it built. A save of the global rule is seen
 * by the resolver itself in the snapshot of the storage, whoever saved it.
 */
class EffectivePolicyResolver
{
	/**
	 * Moment the last private rule was deleted while the rules still counted; editing sessions opened before
	 * it are not amnestied.
	 */
	public const REMOVED_AT_OPTION_NAME = 'disk_restrictions_format_rules_removed_at';
	/**
	 * Moment the update retired the private rules, stamped once; editing sessions opened before it
	 * are not amnestied.
	 */
	public const RETIRED_AT_OPTION_NAME = 'disk_restrictions_format_rules_retired_at';

	private ?EffectivePolicy $globalPolicy = null;
	private ?array $globalSnapshot = null;

	public function __construct(
		protected readonly FormatPolicyStorage $policyStorage,
	)
	{
	}

	/**
	 * @param int|null $userId User performing the write; every user gets the global rule.
	 * @return EffectivePolicy
	 */
	public function resolve(?int $userId): EffectivePolicy
	{
		$this->forgetPolicyOfChangedGlobalRule();

		return $this->getGlobalPolicy();
	}

	/**
	 * Forgets the policy kept for the hit, so the next resolve reads the global rule again.
	 */
	public function reset(): void
	{
		$this->globalPolicy = null;
		$this->globalSnapshot = null;
	}

	/**
	 * The storage keeps the parsed snapshot until the global rule is saved, so the same snapshot
	 * compares identical at no cost, and a saved one drops the policy built over the old one.
	 */
	private function forgetPolicyOfChangedGlobalRule(): void
	{
		$snapshot = $this->policyStorage->read();
		if ($this->globalSnapshot !== null && $this->globalSnapshot !== $snapshot)
		{
			$this->reset();
		}

		$this->globalSnapshot = $snapshot;
	}

	protected function getGlobalPolicy(): EffectivePolicy
	{
		if ($this->globalPolicy === null)
		{
			$global = $this->policyStorage->read();

			$this->globalPolicy = new EffectivePolicy(
				extensionMap: array_fill_keys($global['extensions'], true),
				blockNoExtension: $global['blockNoExtension'],
				changedAt: max($global['savedAt'], $this->readRemovedAt()),
			);
		}

		return $this->globalPolicy;
	}

	private function readRemovedAt(): int
	{
		return max(
			$this->readStamp(self::REMOVED_AT_OPTION_NAME),
			$this->readStamp(self::RETIRED_AT_OPTION_NAME),
		);
	}

	protected function readStamp(string $optionName): int
	{
		return (int)Option::get(Driver::INTERNAL_MODULE_ID, $optionName, '0');
	}
}
