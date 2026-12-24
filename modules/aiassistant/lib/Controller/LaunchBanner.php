<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\LaunchBanner\Enum\FileLaunchBannerCloseType;
use Bitrix\AiAssistant\LaunchBanner\Service\FileLaunchBannerService;
use Bitrix\AiAssistant\LaunchBanner\Service\ImageLaunchBannerService;
use Bitrix\AiAssistant\LaunchBanner\Service\LaunchBannerService;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;

class LaunchBanner extends Controller
{
	public function getStateAction(LaunchBannerService $service, ?string $section = null): array
	{
		$userId = (int)$this->getCurrentUser()?->getId();

		if (Feature::getInstance()->isLaunchBannerTargetingEnabled())
		{
			$section = strtoupper($section ?? '');
			if (!$service->shouldShowForSection($userId, $section))
			{
				$service->rememberTargetingRejection($userId, $section);

				return [
					'show' => false,
					'section' => null,
				];
			}

			return [
				'show' => true,
				'section' => $section,
				'useTriggers' => $service->canUseTriggers(),
			];
		}

		if (!$service->shouldShow($userId))
		{
			return [
				'show' => false,
				'section' => null,
			];
		}

		return [
			'show' => true,
			'section' => $service->getSection(),
			'useTriggers' => $service->canUseTriggers(),
		];
	}

	public function markShownAction(LaunchBannerService $service): array
	{
		$service->markShown((int)$this->getCurrentUser()?->getId());

		return ['ok' => true];
	}

	public function getFileStateAction(FileLaunchBannerService $service, ?string $section = null): array
	{
		return $service
			->getState((int)$this->getCurrentUser()?->getId(), $section)
			->toArray()
		;
	}

	public function getImageStateAction(ImageLaunchBannerService $service, ?string $section = null): array
	{
		return $service
			->getState((int)$this->getCurrentUser()?->getId(), $section)
			->toArray()
		;
	}

	public function markFileClosedAction(
		FileLaunchBannerService $service,
		string $closeType,
		?string $section = null,
	): ?array
	{
		$type = FileLaunchBannerCloseType::tryFrom($closeType);
		if ($type === null)
		{
			$this->addError(new Error(
				Loc::getMessage('AIASSISTANT_LAUNCH_BANNER_INVALID_CLOSE_TYPE') ?? 'Could not close',
				'invalid_close_type',
			));

			return null;
		}

		$result = $service->markFileClosed((int)$this->getCurrentUser()?->getId(), $type, $section);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	/**
	 * $section keeps the request shape of the announcement contour the same across its actions; the
	 * terminal mark itself does not depend on the section the client was on.
	 */
	public function markImageClosedAction(ImageLaunchBannerService $service, ?string $section = null): ?array
	{
		$result = $service->markImageClosed((int)$this->getCurrentUser()?->getId());
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	/**
	 * $section keeps the request shape of the announcement contour the same across its actions; which
	 * chat is opened does not depend on the section the client was on.
	 *
	 * A refusal is an outcome of the action, not a failure of the transport: it travels as an ordinary
	 * answer, so the client reads the code and the one-shot of DTO-02 instead of a rejected promise.
	 */
	public function openImageOnboardingChatAction(
		ImageLaunchBannerService $service,
		?string $section = null,
	): array
	{
		return $service
			->openImageOnboardingChat((int)$this->getCurrentUser()?->getId())
			->toArray()
		;
	}

	/**
	 * A refusal is an outcome of the action, not a failure of the transport: it travels as an ordinary
	 * answer, so the client reads the code and the one-shot of the DTO instead of a rejected promise.
	 */
	public function openFileOnboardingChatAction(
		FileLaunchBannerService $service,
		?string $section = null,
	): array
	{
		return $service
			->openFileOnboardingChat((int)$this->getCurrentUser()?->getId(), $section)
			->toArray()
		;
	}
}
