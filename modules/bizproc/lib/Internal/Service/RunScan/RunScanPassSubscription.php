<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanSubscription;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlSubscription;
use Bitrix\Main\Type\DateTime;

/**
 * A subscription taking part in a pass: the row of the scanner as its source sees it, and the subscription of the
 * base the access is decided and the firings are addressed by. The cursor of the queue belongs to the source
 * ({@see RunScanSourceState}).
 */
final class RunScanPassSubscription
{
	public readonly ?DateTime $servedAt;

	/**
	 * @param string|null $deniedHash the hash of the decision on the access its open refusals were brought in line
	 * with ({@see RunScanAccessGate})
	 */
	public function __construct(
		public readonly RunScanSubscription $subscription,
		public readonly ProcessControlSubscription $base,
		?DateTime $servedAt = null,
		public readonly ?string $deniedHash = null,
	)
	{
		$this->servedAt = $servedAt === null ? null : clone $servedAt;
	}

	public function getId(): int
	{
		return $this->subscription->id;
	}

	public function getTriggerType(): string
	{
		return $this->subscription->triggerType;
	}

	/**
	 * @param array<int|string> $sourceTemplateIds
	 */
	public function withSourceTemplateIds(array $sourceTemplateIds): self
	{
		return new self(
			$this->subscription->withSourceTemplateIds($sourceTemplateIds),
			$this->base,
			$this->servedAt,
			$this->deniedHash,
		);
	}
}
