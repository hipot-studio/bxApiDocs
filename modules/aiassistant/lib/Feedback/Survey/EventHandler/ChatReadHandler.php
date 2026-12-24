<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\EventHandler;

use Bitrix\AiAssistant\Feedback\Survey\Analytics\SurveyAnalytics;
use Bitrix\AiAssistant\Feedback\Survey\Config\SurveyVersionProvider;
use Bitrix\AiAssistant\Feedback\Survey\Dto\SurveyForm;
use Bitrix\AiAssistant\Feedback\Survey\Repository\SurveyFormRepository;
use Bitrix\AiAssistant\Feedback\Survey\Repository\SurveyStateRepository;
use Bitrix\Main\Application;
use Bitrix\Main\Result;

/**
 * Counts the show of the survey form by the reading of the message it lives in.
 *
 * There is no other way to know that the form has been seen: the portal has no visibility tracker
 * and no controller the client could report a show to (owner decision 10). The reading mark is
 * what the chat already keeps, and it is reported for every surface the same way - a message read
 * on the phone and on the desktop is one and the same mark.
 *
 * The first show is what spends an attempt of the survey (AC-033), and it spends exactly one: the
 * form remembers the moment it was first read, so reading the same message again changes nothing.
 * Recognizing the form as postponed later does not spend a second attempt either - the attempt of
 * that form is already counted here.
 *
 * The events of the reading belong to im and are sent the legacy way, so the handler is called
 * with the plain array of their fields.
 */
final class ChatReadHandler
{
	public const STATUS_IGNORED = 'ignored';
	public const STATUS_SHOWN = 'shown';
	public const STATUS_REPEATED = 'repeated';
	public const STATUS_FAILED = 'failed';

	private const LOCK_PREFIX = 'aiassistant_feedback_survey_show_';
	private const LOCK_TIMEOUT = 5;

	private SurveyFormRepository $formRepository;
	private SurveyStateRepository $stateRepository;
	private SurveyAnalytics $analytics;
	private SurveyVersionProvider $versionProvider;

	public function __construct(
		?SurveyFormRepository $formRepository = null,
		?SurveyStateRepository $stateRepository = null,
		?SurveyAnalytics $analytics = null,
		?SurveyVersionProvider $versionProvider = null,
	)
	{
		$this->formRepository = $formRepository ?? new SurveyFormRepository();
		$this->stateRepository = $stateRepository ?? new SurveyStateRepository();
		$this->analytics = $analytics ?? new SurveyAnalytics();
		$this->versionProvider = $versionProvider ?? new SurveyVersionProvider();
	}

	/**
	 * @param array<string, mixed> $fields fields of the read event of im: CHAT_ID, START_ID, END_ID,
	 *                                     USER_ID and the rest, which the survey has no use for
	 */
	public static function handle(array $fields): void
	{
		try
		{
			(new self())->process($fields);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	/**
	 * @param array<string, mixed> $fields
	 *
	 * @return Result always successful; the data tells what has been done with the reading
	 */
	public function process(array $fields): Result
	{
		$userId = (int)($fields['USER_ID'] ?? 0);
		$chatId = (int)($fields['CHAT_ID'] ?? 0);
		$endId = (int)($fields['END_ID'] ?? 0);

		if ($userId <= 0 || $chatId <= 0 || $endId <= 0)
		{
			return $this->status(self::STATUS_IGNORED);
		}

		// Every reading of every chat of the portal comes through here, so a survey that is switched
		// off must cost nothing: no query of the forms, no attempt spent, no event of the funnel.
		// The provider is the single place that knows the flag and the period of the survey.
		if ($this->versionProvider->getActive() === null)
		{
			return $this->status(self::STATUS_IGNORED);
		}

		// The form belongs to one user in one chat, so a reading by anybody else and a reading of
		// another chat find nothing. A reading that has not reached the message of the form finds
		// nothing either: the user has read the dialog only up to it.
		$form = $this->formRepository->getUnshownInChat($userId, $chatId, $endId);
		if ($form === null)
		{
			return $this->status(self::STATUS_IGNORED);
		}

		return $this->registerShow($form);
	}

	/**
	 * The message is read on two devices at once often enough for the pair of readings to meet
	 * here, and only one of them may spend the attempt - hence the lock around the pair of writes.
	 */
	private function registerShow(SurveyForm $form): Result
	{
		$connection = Application::getConnection();
		$lockKey = self::LOCK_PREFIX . $form->formId;

		if (!$connection->lock($lockKey, self::LOCK_TIMEOUT))
		{
			return $this->status(self::STATUS_FAILED);
		}

		try
		{
			$showResult = $this->formRepository->registerShow($form->formId);
			if (!$showResult->isSuccess())
			{
				return $this->status(self::STATUS_FAILED);
			}

			if (($showResult->getData()['isFirstShow'] ?? false) !== true)
			{
				return $this->status(self::STATUS_REPEATED);
			}

			$attempt = $this->countAttempt($form);
			$this->analytics->sendShow($form, $attempt, true);

			return $this->status(self::STATUS_SHOWN);
		}
		finally
		{
			$connection->unlock($lockKey);
		}
	}

	/**
	 * The attempt is counted on the state of the version the form was delivered under: a form that
	 * outlived its version says nothing about the version that replaced it.
	 */
	private function countAttempt(SurveyForm $form): int
	{
		$attemptResult = $this->stateRepository->registerShow(
			$form->userId,
			$form->surveyCode,
			$form->surveyVersion,
		);

		return (int)($attemptResult->getData()['attempt'] ?? 0);
	}

	private function status(string $status): Result
	{
		$result = new Result();
		$result->setData(['status' => $status]);

		return $result;
	}
}
