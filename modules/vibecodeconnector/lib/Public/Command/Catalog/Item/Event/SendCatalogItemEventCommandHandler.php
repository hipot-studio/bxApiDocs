<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Catalog\Item\Event;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Main\Web\Json;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItem;
use Bitrix\Vibecodeconnector\Internal\Integration\Bizproc\AppEventStarter;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\AccessCodes;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\PortalUserProvider;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemFilter;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemRepository;
use Bitrix\Vibecodeconnector\Internal\Repository\Pairing\PairingRepository;
use Bitrix\Vibecodeconnector\Internal\Service\Auth\CloudSharedVerifier;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Release\ReleaseService;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Event\CatalogItemEventKeyStore;
use Bitrix\Vibecodeconnector\Public\Service\AvailabilityService;

final class SendCatalogItemEventCommandHandler
{
	private const DATA_SIZE_LIMIT = 262144;
	private const KEY_MAX_LENGTH = 255;

	private const OUTCOMES = [
		'ACCEPTED' => [ReleaseService::STATUS_SUCCESS, 'The event is passed to the start of the processes'],
		'DUPLICATE' => [ReleaseService::STATUS_SUCCESS, 'The event with this key has already been accepted'],
		'EVENT_IN_PROGRESS' => [ReleaseService::STATUS_RETRYABLE, 'The event with this key is being handled'],
		'STORAGE_FAILED' => [ReleaseService::STATUS_RETRYABLE, 'The storage of the event keys has failed'],
		'LOOKUP_FAILED' => [ReleaseService::STATUS_RETRYABLE, 'The card or its owner cannot be read'],
		AppEventStarter::BIZPROC_UNAVAILABLE => [
			ReleaseService::STATUS_RETRYABLE,
			'Business processes are unavailable',
		],
		'START_FAILED' => [ReleaseService::STATUS_RETRYABLE, 'The processes have not been started'],
		'FEATURE_DISABLED' => [ReleaseService::STATUS_PERMANENT_REJECT, 'Solution events are disabled'],
		'EVENT_KEY_INVALID' => [
			ReleaseService::STATUS_PERMANENT_REJECT,
			'The event key is missing, empty or longer than 255 characters',
		],
		'DATA_INVALID' => [
			ReleaseService::STATUS_PERMANENT_REJECT,
			'The data is not JSON of a scalar, an object or an array',
		],
		'DATA_TOO_LARGE' => [ReleaseService::STATUS_PERMANENT_REJECT, 'The data is longer than 262144 bytes'],
		'EVENT_KEY_CONFLICT' => [
			ReleaseService::STATUS_PERMANENT_REJECT,
			'The event key has already been used for other data or another card',
		],
		'CARD_NOT_FOUND' => [ReleaseService::STATUS_PERMANENT_REJECT, 'The card is not found'],
		'CARD_INACTIVE' => [ReleaseService::STATUS_PERMANENT_REJECT, 'The card is deactivated'],
		'ISSUER_MISMATCH' => [
			ReleaseService::STATUS_PERMANENT_REJECT,
			'The card is not bound to the server of the token',
		],
		'OWNER_INACTIVE' => [ReleaseService::STATUS_PERMANENT_REJECT, 'The owner of the card is not active'],
		'APP_NOT_ELIGIBLE' => [
			ReleaseService::STATUS_PERMANENT_REJECT,
			'The card is not a solution available to its owner',
		],
		AppEventStarter::TARIFF_RESTRICTED => [
			ReleaseService::STATUS_PERMANENT_REJECT,
			'The start of processes by an event is restricted by the tariff',
		],
	];

	public function __construct(
		private readonly CatalogItemEventKeyStore $keyStore = new CatalogItemEventKeyStore(),
		private readonly CatalogItemRepository $itemRepository = new CatalogItemRepository(),
		private readonly PortalUserProvider $users = new PortalUserProvider(),
		private readonly AccessCodes $accessCodes = new AccessCodes(),
		private readonly AppEventStarter $starter = new AppEventStarter(),
		private readonly CloudSharedVerifier $cloudSlot = new CloudSharedVerifier(),
		private readonly PairingRepository $pairings = new PairingRepository(),
	)
	{
	}

	public function __invoke(SendCatalogItemEventCommand $command): Result
	{
		$key = trim($command->idempotencyKey);
		if ($key === '' || mb_strlen($key) > self::KEY_MAX_LENGTH)
		{
			return $this->answer('EVENT_KEY_INVALID');
		}

		if (strlen($command->data) > self::DATA_SIZE_LIMIT)
		{
			return $this->answer('DATA_TOO_LARGE');
		}

		try
		{
			$data = Json::decode($command->data);
		}
		catch (ArgumentException)
		{
			return $this->answer('DATA_INVALID');
		}
		if (!is_scalar($data) && !is_array($data))
		{
			return $this->answer('DATA_INVALID');
		}

		if (!$this->keyStore->lock($command->issuer, $key))
		{
			return $this->answer('EVENT_IN_PROGRESS');
		}

		try
		{
			return $this->handle($command, $key, $data);
		}
		finally
		{
			$this->keyStore->unlock($command->issuer, $key);
		}
	}

	private function handle(SendCatalogItemEventCommand $command, string $key, mixed $data): Result
	{
		$fingerprint = CatalogItemEventKeyStore::fingerprint($command->catalogItemId, $command->data);
		try
		{
			$remembered = $this->keyStore->find($command->issuer, $key);
		}
		catch (SystemException)
		{
			return $this->answer('STORAGE_FAILED');
		}
		if ($remembered !== null)
		{
			return $this->answer($remembered === $fingerprint ? 'DUPLICATE' : 'EVENT_KEY_CONFLICT');
		}

		if (!ServiceLocator::getInstance()->get(AvailabilityService::class)->isAppApiNodeEnabled())
		{
			return $this->answer('FEATURE_DISABLED');
		}

		try
		{
			$item = $command->catalogItemId > 0 ? $this->itemRepository->getById($command->catalogItemId) : null;
			$refusal = $this->checkCard($item, $command->issuer);
		}
		catch (SystemException)
		{
			return $this->answer('LOOKUP_FAILED');
		}
		if ($refusal !== null)
		{
			return $this->answer($refusal);
		}

		$refusal = $this->starter->refusal();
		if ($refusal !== null)
		{
			return $this->answer($refusal);
		}

		if (!$this->keyStore->remember($command->issuer, $key, $fingerprint))
		{
			return $this->answer('STORAGE_FAILED');
		}

		$started = $this->starter->start($item->getOwnerId(), $command->catalogItemId, $data);
		if ($started->getData()['accepted'])
		{
			return $this->answer('ACCEPTED')->addErrors($started->getErrors());
		}

		$result = $this->answer('START_FAILED')->addErrors($started->getErrors());
		if (!$this->keyStore->forget($command->issuer, $key))
		{
			$result->addError(new Error(
				sprintf(
					'The key of a failed app event of catalog item %d is not forgotten: a repeat is a duplicate',
					$command->catalogItemId,
				),
				'APP_EVENT_KEY_NOT_FORGOTTEN',
			));
		}

		return $result;
	}

	private function checkCard(?CatalogItem $item, string $issuer): ?string
	{
		if ($item === null)
		{
			return 'CARD_NOT_FOUND';
		}

		if ($item->isDeactivated())
		{
			return 'CARD_INACTIVE';
		}

		if ($issuer === '')
		{
			return 'ISSUER_MISMATCH';
		}
		if ($this->pairings->findByIss($issuer) !== null)
		{
			if ($item->getPairingIss() !== $issuer)
			{
				return 'ISSUER_MISMATCH';
			}
		}
		elseif (
			!$this->cloudSlot->isApplicable($issuer)
			|| ((string)$item->getPairingIss() !== '' && $item->getPairingIss() !== $issuer)
		)
		{
			return 'ISSUER_MISMATCH';
		}

		$ownerId = $item->getOwnerId();
		if (!$this->users->isActive($ownerId))
		{
			return 'OWNER_INACTIVE';
		}

		$isEligible = $this->itemRepository->exists(
			(new CatalogItemFilter())
				->accessibleToUser($ownerId, $this->accessCodes->getUserCodes($ownerId))
				->appsOnly([(int)$item->getId()], $this->cloudSlot->isSlotAvailable()),
		);

		return $isEligible ? null : 'APP_NOT_ELIGIBLE';
	}

	private function answer(string $code): Result
	{
		[$status, $message] = self::OUTCOMES[$code];

		return (new Result())->setData(['status' => $status, 'code' => $code, 'message' => $message]);
	}
}
