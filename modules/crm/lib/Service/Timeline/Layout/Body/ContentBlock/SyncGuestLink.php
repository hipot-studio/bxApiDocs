<?php

namespace Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock;

use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock;

/**
 * The guest link row of a Sync card, rendered by the JS component 'SyncGuestLink' of the Sync controller.
 *
 * It carries no link: the author gets it on demand by crm.activity.sync.getGuestLink.
 */
final class SyncGuestLink extends ContentBlock
{
	/**
	 * @param array<string, string> $texts
	 */
	public function __construct(
		private readonly int $activityId,
		private readonly array $texts,
	)
	{
	}

	public function getRendererName(): string
	{
		return 'SyncGuestLink';
	}

	protected function getProperties(): ?array
	{
		return ['activityId' => $this->activityId] + $this->texts;
	}
}
