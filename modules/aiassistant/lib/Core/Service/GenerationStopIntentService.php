<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Enum\GenerationStopClaim;
use Bitrix\AiAssistant\Core\Repository\GenerationStopRepository;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;

/**
 * The user's wish to stop a turn, and the moment it was handed over to Marta. Nothing else: whether
 * the turn actually stopped is decided by the terminal callback, not here.
 *
 * Callers must already hold the pending lock of the turn (see SendContextualStatus::buildPendingLockKey).
 * That lock is what makes the read-then-write pairs below atomic against each other, and it is taken
 * by the callers for other reasons anyway - taking it here as well would self-deadlock.
 */
class GenerationStopIntentService
{
	/** Records the wish, or refreshes it while nobody has picked it up. */
	public function request(string $contextId): bool
	{
		if ($contextId === '')
		{
			return false;
		}

		$intent = $this->getRepository()->find($contextId);
		if ($intent === null)
		{
			return $this->getRepository()->add($contextId, new DateTime());
		}

		// Already handed to Marta: the interrupt is on its way and a later click changes nothing.
		if ($intent['ACKNOWLEDGED_AT'] !== null)
		{
			return true;
		}

		return $this->getRepository()->refreshRequestedAt($contextId, new DateTime());
	}

	/** Hands the wish over to the caller, marking it as handed over on the first call. */
	public function claim(string $contextId): GenerationStopClaim
	{
		if ($contextId === '')
		{
			return GenerationStopClaim::NotRequested;
		}

		$intent = $this->getRepository()->find($contextId);
		if ($intent === null)
		{
			return GenerationStopClaim::NotRequested;
		}

		if ($intent['ACKNOWLEDGED_AT'] !== null)
		{
			return GenerationStopClaim::AlreadyClaimed;
		}

		$this->getRepository()->acknowledge($contextId, new DateTime());

		return GenerationStopClaim::JustClaimed;
	}

	/** Every terminal path drops the intent, and more than one of them may run for the same turn. */
	public function drop(string $contextId): bool
	{
		return $this->getRepository()->delete($contextId);
	}

	protected function getRepository(): GenerationStopRepository
	{
		return ServiceLocator::getInstance()->get(GenerationStopRepository::class);
	}
}
