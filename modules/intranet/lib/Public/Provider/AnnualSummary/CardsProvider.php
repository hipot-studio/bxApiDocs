<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Provider\AnnualSummary;

use Bitrix\Intranet\Exception\AnnualSummaryNotReadyException;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\Card;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\CardCollection;
use Bitrix\Intranet\Internal\Integration\Main\AnnualSummarySign;
use Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedCardTextsSource;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;

final class CardsProvider
{
	private const ASSET_PATH = '/bitrix/js/intranet/notify-banner/annual-summary/assets/';

	private const METRIC_ASSETS = [
		'vibecodeconnector.cowork_active_minutes' => 'tool-cowork',
		'im.received_reactions' => 'tool-reactions',
		'ai.chat_requests_total' => 'tool-bitrixgpt',
		'tasks.created_audio_tasks' => 'tool-voice-tasks',
		'tasks.completed_tasks' => 'tool-tasks-closed',
		'socialnetwork.created_ai_projects' => 'tool-projects',
		'im.sent_messages' => 'tool-messages',
		'crm.closed_deals' => 'tool-crm',
		'disk.created_boards' => 'tool-boards',
		'bizproc.started_workflows' => 'tool-automation',
		'stafftrack.checkins' => 'tool-checkin',
		'note.created_collections' => 'tool-knowledge-base',
		'call.calls_count' => 'tool-sync',
	];

	public static function getByUserId(int $userId): CardCollection
	{
		return self::buildCards($userId, false);
	}

	public static function isReady(int $userId): bool
	{
		return self::buildCards($userId, true) !== null;
	}

	private static function buildCards(int $userId, bool $requireReady): ?CardCollection
	{
		$provider = new GenerationUserProvider();
		$summaries = $provider->getSummaries($userId);
		$top = $provider->getTop($summaries, $provider->getThresholds());
		$topType = $top->first()?->getId();
		$savedCards = [];
		foreach ((new PreparedCardTextsSource())->getByUserId($userId, $summaries) as $card)
		{
			$savedCards[$card->getCardType()] = $card;
		}

		$prediction = ($savedCards['prediction'] ?? null)?->getDescription();
		if ($requireReady && !self::hasText($prediction))
		{
			return null;
		}

		Loc::loadMessages(__FILE__);
		$cards = new CardCollection(new Card(
			type: 'welcome',
			title: Loc::getMessage('INTRANET_ANNUAL_SUMMARY_WELCOME_TITLE'),
			description: Loc::getMessage('INTRANET_ANNUAL_SUMMARY_WELCOME_DESCRIPTION'),
			illustration: self::ASSET_PATH . 'cover.webp',
		));
		$topAvatarAsset = 'avatar-stub.webp';
		$avatarMessageSuffix = 'STUB';
		foreach ($top as $summary)
		{
			$type = $summary->getId();
			$card = $savedCards[$type] ?? null;
			if (
				!isset(self::METRIC_ASSETS[$type])
				|| $card === null
				|| !self::hasText($card->getTitle())
				|| !self::hasText($card->getStatistic())
			)
			{
				if ($requireReady)
				{
					return null;
				}

				continue;
			}

			$cards->add(new Card(
				type: $type,
				title: $card->getTitle(),
				description: $card->getDescription(),
				illustration: self::ASSET_PATH . self::METRIC_ASSETS[$type] . '.webp',
				subtitle: $card->getStatistic(),
			));
			if ($type === $topType)
			{
				$topAvatarAsset = str_replace('tool-', 'avatar-', self::METRIC_ASSETS[$type]) . '.webp';
				$avatarMessageSuffix = strtoupper(str_replace(['tool-', '-'], ['', '_'], self::METRIC_ASSETS[$type]));
			}
		}

		$avatarMessagePrefix = 'INTRANET_ANNUAL_SUMMARY_2026_AVATAR_' . $avatarMessageSuffix;
		$cards->add(new Card(
			type: 'avatar',
			title: Loc::getMessage($avatarMessagePrefix . '_NAME'),
			description: Loc::getMessage($avatarMessagePrefix . '_DESCRIPTION'),
			illustration: self::ASSET_PATH . $topAvatarAsset,
		));
		$cards->add(new Card(
			type: 'gift',
			title: $prediction ?? '',
			description: '',
			illustration: self::ASSET_PATH . 'gift.webp',
		));

		return $cards;
	}

	private static function hasText(?string $text): bool
	{
		return $text !== null && trim($text) !== '';
	}

	public static function getSignedCards(int $userId, bool $requireReady = false): array
	{
		$collection = self::buildCards($userId, $requireReady);
		if ($collection === null)
		{
			throw new AnnualSummaryNotReadyException('Annual summary is not ready.');
		}

		$cards = $collection->toArray();
		$signer = new AnnualSummarySign();
		$signedUserId = $signer->sign((string)$userId);
		foreach ($cards as $index => $card)
		{
			if ($card['type'] === 'gift')
			{
				$cards[$index]['giftUrl'] = match (Application::getInstance()->getLicense()->getRegion())
				{
					'ru' => 'https://offers.bitrix24.ru/offers?utm_source=portal&utm_medium=referral'
						. '&utm_campaign=ru_action_winter2026&utm_content=popup-prognos-smm',
					'by' => 'https://offers.bitrix24.by/offers?utm_source=portal&utm_medium=referral'
						. '&utm_campaign=by_action_winter2026&utm_content=popup-prognos-smm',
					default => null,
				};
			}

			if (in_array($card['type'], ['welcome', 'gift'], true))
			{
				continue;
			}

			$cards[$index]['signedUserId'] = $signedUserId;
			$cards[$index]['signedType'] = $signer->sign($card['type']);
		}

		return $cards;
	}

	public static function getCard(int $userId, string $type): Card
	{
		$card = self::getByUserId($userId)->find(static fn(Card $card): bool => $card->getType() === $type);
		if (!$card instanceof Card)
		{
			throw new ArgumentException('Unknown annual summary card type', 'type');
		}

		return $card;
	}
}
