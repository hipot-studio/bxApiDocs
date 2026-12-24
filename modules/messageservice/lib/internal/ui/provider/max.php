<?php

declare(strict_types=1);

namespace Bitrix\MessageService\Internal\UI\Provider;

use Bitrix\Main\Localization\Loc;
use Bitrix\MessageService\Public\UI\ConnectionsSlider;
use Bitrix\MessageService\Public\UI\MessageEditor\PromoBanner;
use Bitrix\MessageService\Public\UI\MessageEditor\ViewChannel;
use Bitrix\MessageService\Public\UI\MessageEditor\ViewChannel\Appearance;
use Bitrix\MessageService\Public\UI\MessageEditor\ViewChannel\Icon;
use Bitrix\MessageService\Public\UI\SenderCode;
use Bitrix\MessageService\Sender\Base;
use Bitrix\MessageService\Sender\SmsManager;

final class Max extends Provider
{
	/** Public sender id: the sender class is not referenced to keep this projection independent of it */
	private const SENDER_ID = 'maxbusiness';
	private const SECTION_ICON_PATH = '/bitrix/components/bitrix/messageservice.connections/images/max.svg';
	/** MAX brandbook "Linear gradient": connections slider block, promo banner and round channel icon */
	private const BACKGROUND = 'linear-gradient(309deg, #00CCFF -6.06%, #007AFF 33.55%, #630EFF 65.79%, #AA4CFF 96.45%)';
	private const ICON_COLOR = 'var(--ui-color-base-white-fixed)';
	private const ICON_NAME = 'o-max';

	/**
	 * @inheritDoc
	 */
	public function createConnectionsSliderSections(array $senders): array
	{
		$usedSenders = $this->filterMaxSenders($senders);
		if (empty($usedSenders))
		{
			return [[], []];
		}

		$sectionViewChannels = [];
		foreach ($usedSenders as $sender)
		{
			$sectionViewChannels[] = ConnectionsSlider\Section\ViewChannel::fromEditorViewChannel(
				$this->createViewChannel($sender),
				$sender->getManageUrl(),
			);
		}

		return [
			[
				new ConnectionsSlider\Section(
					(string)Loc::getMessage('MESSAGESERVICE_MAX_SECTION_TITLE'),
					$sectionViewChannels,
					null,
					self::BACKGROUND,
					self::SECTION_ICON_PATH,
				),
			],
			$usedSenders,
		];
	}

	/**
	 * @inheritDoc
	 */
	public function createEditorViewChannels(array $senders): array
	{
		$usedSenders = $this->filterMaxSenders($senders);
		if (empty($usedSenders))
		{
			return [[], []];
		}

		$viewChannels = [];
		foreach ($usedSenders as $sender)
		{
			$viewChannels[] = $this->createViewChannel($sender);
		}

		return [
			$viewChannels,
			$usedSenders,
		];
	}

	/**
	 * @inheritDoc
	 */
	public function createEditorPromoBanners(array $editorViewChannels): array
	{
		$maxChannels = array_filter(
			$editorViewChannels,
			static fn(ViewChannel $vc): bool => $vc->getBackend()->getSenderCode() === SenderCode::SMS_PROVIDER
				&& $vc->getBackend()->getId() === self::SENDER_ID,
		);
		if (empty($maxChannels))
		{
			return [];
		}

		$channel = current($maxChannels);

		return [
			new PromoBanner(
				$this->makeId(SenderCode::SMS_PROVIDER, self::SENDER_ID),
				(string)Loc::getMessage('MESSAGESERVICE_MAX_SECTION_TITLE'),
				(string)Loc::getMessage('MESSAGESERVICE_MAX_PROMO_SUBTITLE'),
				self::BACKGROUND,
				$this->createIcon(),
				null,
				(string)SmsManager::getSenderById($channel->getBackend()->getId())?->getManageUrl(),
			),
		];
	}

	/**
	 * @param Base[] $senders
	 *
	 * @return Base[]
	 */
	private function filterMaxSenders(array $senders): array
	{
		return array_filter(
			$senders,
			static fn(Base $sender): bool => (string)$sender->getId() === self::SENDER_ID,
		);
	}

	private function createViewChannel(Base $sender): ViewChannel
	{
		return ViewChannel::fromSender(
			$this->makeId(SenderCode::SMS_PROVIDER, self::SENDER_ID),
			$sender,
			SenderCode::SMS_PROVIDER,
			$this->createAppearance($sender),
			$sender->canUse(),
			null,
			true,
		);
	}

	private function createAppearance(Base $sender): Appearance
	{
		return new Appearance(
			$this->createIcon(),
			(string)$sender->getName(),
			$this->makeViaCaption((string)$sender->getShortName()),
			(string)Loc::getMessage('MESSAGESERVICE_MAX_CHANNEL_DESCRIPTION'),
		);
	}

	private function createIcon(): Icon
	{
		return new Icon(self::ICON_NAME, self::ICON_COLOR, self::BACKGROUND);
	}
}
