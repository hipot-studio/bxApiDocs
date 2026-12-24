<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration;

use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\Internal\Entity\Integration\Integration;

class IntegrationTitleResolver
{
	public function resolve(Integration $integration): string
	{
		return $integration->getTitle() ?: (string)Loc::getMessage(
			'REST_INTEGRATION_DEFAULT_TITLE',
			['#ID#' => (int)$integration->getId()],
		);
	}
}
