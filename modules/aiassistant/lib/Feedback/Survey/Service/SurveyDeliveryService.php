<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Service;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Feedback\Survey\Analytics\SurveyAnalytics;
use Bitrix\AiAssistant\Feedback\Survey\Config\SurveyVersion;
use Bitrix\AiAssistant\Feedback\Survey\Dto\EligibilityDecisionDto;
use Bitrix\AiAssistant\Feedback\Survey\Dto\SurveyForm;
use Bitrix\AiAssistant\Feedback\Survey\Repository\SurveyFormRepository;
use Bitrix\AiAssistant\Feedback\Survey\Repository\SurveyStateRepository;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UuidGenerator;

/**
 * Writes down the form an allowed answer is about to carry.
 *
 * The record is created before the answer is assembled, because the form is built around its own
 * identifier: the button of every step carries it, and it is the only thing that tells one form of
 * one user from another. The message the form travelled in is written afterwards, by the path that
 * published the answer.
 *
 * The delivery spends no attempt of the survey. An attempt is spent by the first real show of the
 * form - the reading of the message it lives in (AC-033) - so an answer nobody opens costs the user
 * nothing.
 */
final class SurveyDeliveryService
{
	private const LOCK_TIMEOUT = 5;

	private SurveyFormRepository $formRepository;
	private SurveyAnalytics $analytics;
	private SurveyStateRepository $stateRepository;

	public function __construct(
		?SurveyFormRepository $formRepository = null,
		?SurveyAnalytics $analytics = null,
		?SurveyStateRepository $stateRepository = null,
	)
	{
		$this->formRepository = $formRepository ?? new SurveyFormRepository();
		$this->analytics = $analytics ?? new SurveyAnalytics();
		$this->stateRepository = $stateRepository ?? new SurveyStateRepository();
	}

	/**
	 * @param string|null $traceId the generation this answer came from, already validated by the caller
	 *
	 * @return SurveyForm|null the form to build the block of, or null when nothing is delivered
	 */
	public function deliver(
		EligibilityDecisionDto $decision,
		int $chatId,
		string $runId,
		?string $traceId = null,
	): ?SurveyForm
	{
		$version = $decision->version;
		if (!$decision->allowed || $version === null || $decision->userId === null)
		{
			return null;
		}

		// One open form per user per version (AC-013), and none once the version is rated. The
		// answers of one user are published in parallel, and a postponed form of the version stays
		// answerable meanwhile (decision 12 of the ADR), so the checks and the writing of the form
		// are made under the lock the rating is written under: two deliveries do not both find no
		// open form, and a rating does not land between the check of the state and the new form.
		$connection = Application::getConnection();
		$lockKey = SurveyAnswerService::versionLockKey((int)$decision->userId, $version->code, $version->version);
		if (!$connection->lock($lockKey, self::LOCK_TIMEOUT))
		{
			// The funnel would otherwise show a candidate with neither a delivery nor a suppression
			// behind it, and nothing to tell the two apart by.
			$this->getTracedLogger()->warning(
				'Feedback survey form is not delivered: the delivery lock is busy',
				[
					'userId' => $decision->userId,
					'chatId' => $chatId,
					'runId' => $runId,
					'lockTimeout' => self::LOCK_TIMEOUT,
				],
			);

			return null;
		}

		try
		{
			return $this->deliverUnderLock($decision, $version, $chatId, $runId, $traceId);
		}
		finally
		{
			$connection->unlock($lockKey);
		}
	}

	private function deliverUnderLock(
		EligibilityDecisionDto $decision,
		SurveyVersion $version,
		int $chatId,
		string $runId,
		?string $traceId,
	): ?SurveyForm
	{
		// The decision has looked at the open forms of this user already, but that look was taken
		// outside this lock and another answer of the same user may have delivered a form since.
		if ($this->formRepository->getActiveForUser((int)$decision->userId, $version) !== null)
		{
			return null;
		}

		// The answer of the user may have arrived in the same gap: a postponed form of this version
		// stays answerable (decision 12 of the ADR), and an answer given on it ends the participation
		// of the user in the version without leaving an open form behind. A form delivered after that
		// would ask a question already answered - and the answer to it would be refused as a repeat
		// while the form itself stayed open and kept every later survey away.
		$state = $this->stateRepository->getByCode(
			(int)$decision->userId,
			$version->code,
			$version->version,
		);
		if ($state !== null && ($state->answerValue !== null || $state->isCompleted()))
		{
			return null;
		}

		$form = new SurveyForm(
			formId: UuidGenerator::generateV4(),
			userId: (int)$decision->userId,
			surveyCode: $version->code,
			surveyVersion: $version->version,
			chatId: $chatId,
			blockId: SurveyFormBuilder::BLOCK_ID,
			runId: $runId,
			state: SurveyForm::STATE_ACTIVE,
			deliveredAt: new DateTime(),
			traceId: $traceId,
		);

		$createResult = $this->formRepository->create($form);
		if (!$createResult->isSuccess())
		{
			return null;
		}

		$this->analytics->sendDelivered($form, $chatId);

		return $form;
	}

	/**
	 * Writes the message the published answer put the form into. A form whose answer never reached
	 * the chat keeps no message and is never shown to anybody.
	 */
	public function attachMessage(SurveyForm $form, int $messageId): void
	{
		if ($messageId <= 0)
		{
			return;
		}

		$result = $this->formRepository->attachMessage($form->formId, $messageId);
		if ($result->isSuccess())
		{
			return;
		}

		// A record without its message can never be matched: the reading that counts the show names
		// the message, and nothing else finds this form. Left open, it would be the open form of the
		// user for good and refuse every later survey, so it is closed right here - no attempt is
		// spent by a question nobody could be asked, and the next successful run offers a new form.
		// The block is already in the chat, and an answer sent from it is still taken: the submit
		// finds the form by its own identifier and not by the state of the record.
		$this->getTracedLogger()->error(
			'Feedback survey form is not bound to the message it travelled in and is closed',
			[
				'formId' => $form->formId,
				'messageId' => $messageId,
				'errors' => $result->getErrorMessages(),
			],
		);

		$this->close($form);
	}

	/**
	 * Closes a form the user was never asked, so that it stops being the open form of the user: the
	 * answer it was written for never reached the chat, or it reached it without the form block.
	 * The survey itself is not spent by such a form - no attempt is counted for a question nobody
	 * saw - and the next successful run may offer a new one.
	 */
	public function close(SurveyForm $form): void
	{
		$result = $this->formRepository->skip($form->formId);
		if (!$result->isSuccess())
		{
			// A record that could not be closed keeps being the open form of the user, and every
			// later run of the survey is refused because of it.
			$this->getTracedLogger()->error(
				'Feedback survey form is left open: the record could not be closed',
				[
					'formId' => $form->formId,
					'errors' => $result->getErrorMessages(),
				],
			);
		}
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}
}
