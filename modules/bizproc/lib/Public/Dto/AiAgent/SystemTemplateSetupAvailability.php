<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Dto\AiAgent;

final class SystemTemplateSetupAvailability
{
	public const READY = 'ready';

	public const HIDDEN = 'hidden';

	public function __construct(public readonly string $state)
	{
		if (!in_array($state, [self::READY, self::HIDDEN], true))
		{
			throw new \InvalidArgumentException('Unknown system template setup availability state');
		}
	}

	/**
	 * @return array{state: 'ready'|'hidden'}
	 */
	public function toArray(): array
	{
		return ['state' => $this->state];
	}
}
