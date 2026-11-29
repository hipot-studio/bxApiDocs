<?php

namespace Bitrix\Sign\Item\Document\Template;

use Bitrix\Sign\Contract;

/**
 * A place where a template is occupied inside a process: the pair of a smart process and a stage.
 * Several activities on the same stage are one place for the user, so the pair, not an activity,
 * is the unit of the answer.
 */
class UsagePlace implements Contract\Item
{
	public function __construct(
		public readonly string $processTitle,
		public readonly string $stageTitle,
		public readonly ?string $url = null,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'processTitle' => $this->processTitle,
			'stageTitle' => $this->stageTitle,
			'url' => $this->url,
		];
	}
}
