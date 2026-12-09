<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\Main\Localization\Loc;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\IdNormalizer;
use Bitrix\StaffTrack\Internal\Integration\Im\OfficeNotificationGateway;
use Bitrix\StaffTrack\Internal\Integration\Im\OfficeNotificationSender;
use Bitrix\StaffTrack\Internal\Service\OfficesOnboarding\OnboardingAdmission;

class OfficeStaffNotifier
{
	private const PAGE_PATH = 'stafftrack/offices/';
	private const BATCH_SIZE = 50;
	private const MESSAGE_KEY = 'STAFFTRACK_OFFICE_STAFF_NOTIFY_ASSIGNED';

	private OfficeNotificationSender $sender;
	private OnboardingAdmission $admission;

	public function __construct(?OfficeNotificationSender $sender = null, ?OnboardingAdmission $admission = null)
	{
		$this->sender = $sender ?? new OfficeNotificationGateway();
		$this->admission = $admission ?? new OnboardingAdmission();
	}

	/**
	 * @param int[] $userIds
	 */
	public function notifyAssigned(int $officeId, string $title, array $userIds, int $actorId): void
	{
		if ($officeId <= 0 || !$this->admission->isPortalAdmitted())
		{
			return;
		}

		$candidateIds = array_values(array_filter(
			IdNormalizer::normalize($userIds),
			static fn (int $userId): bool => $userId !== $actorId,
		));
		if ($candidateIds === [])
		{
			return;
		}

		foreach (array_chunk($candidateIds, self::BATCH_SIZE) as $batch)
		{
			$this->enqueue(new OfficeStaffNotifyMessage($officeId, $title, $batch, $this->getSiteDir()));
		}
	}

	public function deliver(OfficeStaffNotifyMessage $notification): void
	{
		$officeId = $notification->officeId;
		$link = $notification->siteDir . self::PAGE_PATH . '?office_id=' . $officeId;
		$title = str_replace(['[', ']', '<', '>'], ['(', ')', '‹', '›'], $notification->title);
		$linkedTitle = '[url=' . $link . ']' . $title . '[/url]';
		$message = static fn (?string $languageId = null): string => self::render($linkedTitle, $languageId);
		$plainMessage = static fn (?string $languageId = null): string => self::render($title, $languageId);

		foreach ($this->admission->filterAdmittedUsers($notification->userIds) as $recipientId)
		{
			try
			{
				$this->sender->send($recipientId, $officeId, $message, $plainMessage, $link);
			}
			catch (\Throwable $exception)
			{
				$this->logFailure($exception, $recipientId, $officeId);
			}
		}
	}

	protected function enqueue(OfficeStaffNotifyMessage $notification): void
	{
		$notification->sendToQueue();
	}

	protected function getSiteDir(): string
	{
		return defined('SITE_DIR') ? SITE_DIR : '/';
	}

	protected function logFailure(\Throwable $exception, int $recipientId, int $officeId): void
	{
		AddMessage2Log(
			'OfficeStaffNotifier: the notification of office ' . $officeId . ' for user ' . $recipientId
				. ' failed: ' . $exception->getMessage(),
			'stafftrack',
		);
	}

	private static function render(string $title, ?string $languageId): string
	{
		return (string)Loc::getMessage(self::MESSAGE_KEY, ['#TITLE#' => $title], $languageId);
	}
}
