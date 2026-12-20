<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Transition;

use Bitrix\Main\Security\Random;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\MainPortalFieldsProvider;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\PortalUserProvider;
use Bitrix\Vibecodeconnector\Internal\Integration\Socialservices\NetworkService;
use Bitrix\Vibecodeconnector\Internal\Service\Vibecode\VibecodeUserFields;

final class TransitionFieldsBuilder
{
	use VibecodeUserFields;

	private const NONCE_LENGTH = 32;

	public function __construct(
		private readonly MainPortalFieldsProvider $portalFieldsProvider = new MainPortalFieldsProvider(),
		private readonly NetworkService $networkService = new NetworkService(),
		private readonly PortalUserProvider $portalUserProvider = new PortalUserProvider(),
	) {
	}

	public function build(TransitionSurface $surface, int $userId, array $surfaceFields = []): array
	{
		$fields = [
			'BX_TYPE' => $this->portalFieldsProvider->getPortalType(),
			'BX_LICENCE' => $this->portalFieldsProvider->getLicenseCode(),
			'BX_REGION' => $this->portalFieldsProvider->getLicenseRegion(),
			'SERVER_NAME' => $this->portalFieldsProvider->getServerName(),
		] + $this->buildVibecodeUserFields($userId, $this->networkService, $this->portalUserProvider);

		$fields['LOCALE'] = $this->portalFieldsProvider->getLocale();

		$fields[TransitionSurface::FIELD] = $surface->value;
		$fields += $surfaceFields;
		$fields += [
			'TS' => (string)time(),
			'NONCE' => Random::getString(self::NONCE_LENGTH, true),
		];
		$fields['BX_HASH'] = $this->portalFieldsProvider->sign($fields);

		return $fields;
	}
}
