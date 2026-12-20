<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\AppChat;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Vibecodeconnector\Internal\Config\Feature\AppChatPortalAutoAdd;
use Bitrix\Vibecodeconnector\Internal\Dto\Catalog\Sharing\CatalogShareState;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItem;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItemAccessType;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Vibecode\CatalogItemSender;

final class AppChatAutoAddPolicy
{
	public function __construct(private readonly ?CatalogItemSender $sender = null) {}

	public function isPortalAutoAddEnabled(): bool
	{
		return Feature::isEnabled(AppChatPortalAutoAdd::class, new Context(null));
	}

	public function allowsAudience(CatalogItem $item, bool $portalAutoAddEnabled): ?bool
	{
		if ($portalAutoAddEnabled)
		{
			return true;
		}

		try
		{
			$sender = $this->sender ?? ServiceLocator::getInstance()->get(CatalogItemSender::class);
			$result = $sender->getShareWithHttpClientParameters($item, ['socketTimeout' => 2, 'streamTimeout' => 3]);
			if (!$result->isSuccess())
			{
				return null;
			}

			$state = $result->getData()['shareState'] ?? null;
			if (!$state instanceof CatalogShareState)
			{
				return null;
			}

			return match ($state->audience)
			{
				CatalogShareState::AUDIENCE_PORTAL => false,
				CatalogShareState::AUDIENCE_AUTHENTICATED,
				CatalogShareState::AUDIENCE_PUBLIC => $item->getAccessType() !== CatalogItemAccessType::Public,
				CatalogShareState::AUDIENCE_OWNER_ONLY,
				CatalogShareState::AUDIENCE_SPECIFIC_MEMBERS => true,
				default => null,
			};
		}
		catch (\Throwable)
		{
			return null;
		}
	}
}
