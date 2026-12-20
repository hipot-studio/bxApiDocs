<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Vibecodeconnector\Internal\Dto\AiLimits\AiSubscriptionState;

final class PortalAiSubscriptionConfirmation
{
	private const STORAGE_KEY = 'vibecodeconnector.ai-limits.subscription';
	private const TTL_SECONDS = 43_200;

	private readonly PersistentStorageInterface $storage;

	public function __construct(?PersistentStorageInterface $storage = null)
	{
		$this->storage = $storage ?? ServiceLocator::getInstance()->get(PersistentStorageInterface::class);
	}

	public function confirm(AiSubscriptionState $current): ?AiSubscriptionState
	{
		$previous = $this->storage->get(self::STORAGE_KEY);
		$checkedAt = is_array($previous) ? PlatformDate::parse($previous['checkedAt'] ?? null) : null;
		$payload = $current->toArray();
		if ($checkedAt !== null)
		{
			if (
				($previous['active'] ?? null) === $payload['active']
				&& ($previous['count'] ?? null) === ($payload['count'] ?? null)
				&& ($previous['endsAt'] ?? null) === ($payload['endsAt'] ?? null)
			)
			{
				return new AiSubscriptionState($current->active, $current->count, $current->endsAt, $checkedAt);
			}
			// The UTC wire timestamps sort chronologically at millisecond precision.
			if ($payload['checkedAt'] <= $previous['checkedAt'])
			{
				return null;
			}
		}

		return $this->storage->set(self::STORAGE_KEY, $payload, self::TTL_SECONDS) ? $current : null;
	}
}
