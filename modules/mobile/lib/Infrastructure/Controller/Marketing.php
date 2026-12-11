<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Infrastructure\Controller;

use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\JsonController;
use Bitrix\Main\Result;
use Bitrix\Mobile\Internal\Command\Marketing\DismissBannerCommand;
use Bitrix\Mobile\Internal\Command\Marketing\MarkBannerShownCommand;
use Bitrix\Mobile\Internal\Command\Marketing\RecordGoToWebOpenedCommand;
use Bitrix\Mobile\Internal\Service\Marketing\Banner\DismissBannerHandler;
use Bitrix\Mobile\Internal\Service\Marketing\Banner\MarkBannerShownHandler;
use Bitrix\Mobile\Internal\Service\Marketing\Banner\RecordGoToWebOpenedHandler;
use Bitrix\Mobile\Internal\Provider\Marketing\BannerProvider;

/**
 * The banners of the places of the application (C1). The user is always the one of the session and the
 * moment is always the one of the server: no parameter of the request names either. The default prefilters
 * of JsonController stand: an authorized user, a JSON request, the CSRF token in the ajax scope; the session
 * is closed before an action runs.
 *
 * @phpstan-import-type BannerAnswer from BannerProvider
 */
final class Marketing extends JsonController
{
	/**
	 * No action reads or writes the session, so none holds its lock while it works.
	 *
	 * @return array<string, array{'+prefilters': list<CloseSession>}>
	 */
	public function configureActions(): array
	{
		$config = [];
		foreach (['getBanner', 'markBannerShown', 'dismissBanner', 'recordGoToWebOpened'] as $action)
		{
			$config[$action] = ['+prefilters' => [new CloseSession()]];
		}

		return $config;
	}

	/**
	 * @restMethod mobile.v2.Marketing.getBanner
	 * @return BannerAnswer
	 */
	public function getBannerAction(string $placement, BannerProvider $provider): array
	{
		return $provider->getForPlacement($this->getUserId(), $placement, LANGUAGE_ID);
	}

	/**
	 * @restMethod mobile.v2.Marketing.markBannerShown
	 * @return array{day: string, nextDayAt: int}|null the day of the portal, null on an error
	 */
	public function markBannerShownAction(
		string $code,
		MarkBannerShownHandler $handler,
		?string $impressionId = null,
	): ?array
	{
		/** @var array{day: string, nextDayAt: int}|null $answer */
		$answer = $this->answer((new MarkBannerShownCommand($this->getUserId(), $code, $handler, $impressionId))->run());

		return $answer;
	}

	/**
	 * @restMethod mobile.v2.Marketing.dismissBanner
	 * @return array{day: string, nextDayAt: int, dismiss?: 'day'}|null the day of the portal and the refusal
	 *     written, none while the banners are switched off; null on an error
	 */
	public function dismissBannerAction(string $code, DismissBannerHandler $handler): ?array
	{
		/** @var array{day: string, nextDayAt: int, dismiss?: 'day'}|null $answer */
		$answer = $this->answer((new DismissBannerCommand($this->getUserId(), $code, $handler))->run());

		return $answer;
	}

	/**
	 * @restMethod mobile.v2.Marketing.recordGoToWebOpened
	 * @return array{recorded: bool}|null whether the opening was recorded now, null on an error
	 */
	public function recordGoToWebOpenedAction(RecordGoToWebOpenedHandler $handler): ?array
	{
		/** @var array{recorded: bool}|null $answer */
		$answer = $this->answer((new RecordGoToWebOpenedCommand($this->getUserId(), $handler))->run());

		return $answer;
	}

	private function answer(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	private function getUserId(): int
	{
		return (int)$this->getCurrentUser()?->getId();
	}
}
