<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Service;

use Bitrix\AiAssistant\External\AiNode\Service\LanguageDirectiveBuilder;
use Bitrix\AiAssistant\Feedback\Survey\Dto\SurveyForm;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockItem;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockService;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Publishes the revision of the survey block the form has grown into.
 *
 * The steps of the survey are revisions of one block, so what the user sees is changed
 * by replacing the content of the block in the message that is already in the history. The call
 * happens right after the write and inside the same request: the client of im gets the answer of
 * the controller and the updated message one after another.
 *
 * A failed update is a failure of the picture and not of the answer: the rating is already stored,
 * nothing is rolled back and the user is told nothing - the failure goes to the error event and to
 * the log.
 */
class SurveyBlockUpdater
{
	public const ERROR_MESSAGE_NOT_FOUND = 'SURVEY_FORM_MESSAGE_NOT_FOUND';
	public const ERROR_BLOCK_UPDATE_FAILED = 'SURVEY_FORM_BLOCK_UPDATE_FAILED';

	private SurveyFormBuilder $formBuilder;
	private SurveySubmitErrorReporter $errorReporter;

	public function __construct(
		?SurveyFormBuilder $formBuilder = null,
		?SurveySubmitErrorReporter $errorReporter = null,
	)
	{
		$this->formBuilder = $formBuilder ?? new SurveyFormBuilder();
		$this->errorReporter = $errorReporter ?? new SurveySubmitErrorReporter();
	}

	/**
	 * @return Result data `step` - the published revision, or null when the form asks for nothing
	 *                new; `published` - whether the block of the message has been replaced
	 */
	public function advance(SurveyForm $form): Result
	{
		$step = $this->resolveStep($form);
		if ($step === null)
		{
			return $this->result(null, false);
		}

		return $this->publishSafely($form, $step);
	}

	private function publishSafely(SurveyForm $form, string $step): Result
	{
		try
		{
			return $this->publish($form, $step);
		}
		catch (\Throwable $exception)
		{
			$failure = (new Result())->addError(
				new Error($exception->getMessage(), self::ERROR_BLOCK_UPDATE_FAILED),
			);
			$this->report($form, $step, SurveySubmitErrorReporter::REASON_UNEXPECTED, $failure);

			return $failure;
		}
	}

	/**
	 * Publishes the final revision on a form that asks nothing any more although nobody has
	 * answered it: the version is rated on another form of the user. Left as it is, the block would
	 * keep a button that takes the answer and changes nothing (AC-030, decision 12 of the ADR).
	 *
	 * A form that has not reached its message yet has no block to replace; its button, once
	 * published, ends up here on the first press.
	 *
	 * @return Result data as of advance()
	 */
	public function complete(SurveyForm $form): Result
	{
		if ($form->chatId === null || $form->messageId === null || $form->messageId <= 0)
		{
			return $this->result(null, false);
		}

		return $this->publishSafely($form, SurveyFormBuilder::STEP_COMPLETED);
	}

	protected function resolveMessage(int $chatId, int $messageId): ?Message
	{
		return Chat::getInstance($chatId)->getMessage($messageId);
	}

	protected function updateBlock(Message $message, BlockItem $blockItem): bool
	{
		return (new BlockService())
			->updateBlock($message, SurveyFormBuilder::BLOCK_ID, $blockItem)
			->isSuccess()
		;
	}

	protected function resolveLanguageCode(int $userId): string
	{
		return (string)(new LanguageDirectiveBuilder())->resolveLanguageCode($userId);
	}

	private function publish(SurveyForm $form, string $step): Result
	{
		$message = $this->resolveFormMessage($form);
		if ($message === null)
		{
			$failure = (new Result())->addError(
				new Error('Message of the survey form is not found', self::ERROR_MESSAGE_NOT_FOUND),
			);
			$this->report($form, $step, SurveySubmitErrorReporter::REASON_BLOCK_UPDATE, $failure);

			return $failure;
		}

		if (!$this->updateBlock($message, $this->buildStep($form, $step)))
		{
			$failure = (new Result())->addError(
				new Error('Survey block is not updated', self::ERROR_BLOCK_UPDATE_FAILED),
			);
			$this->report($form, $step, SurveySubmitErrorReporter::REASON_BLOCK_UPDATE, $failure);

			return $failure;
		}

		return $this->result($step, true);
	}

	private function resolveFormMessage(SurveyForm $form): ?Message
	{
		if ($form->chatId === null || $form->messageId === null || $form->messageId <= 0)
		{
			return null;
		}

		return $this->resolveMessage($form->chatId, $form->messageId);
	}

	private function buildStep(SurveyForm $form, string $step): BlockItem
	{
		$languageCode = $this->resolveLanguageCode($form->userId);

		return $step === SurveyFormBuilder::STEP_COMPLETED
			? $this->formBuilder->buildCompletedStep($languageCode)
			: $this->formBuilder->buildCommentStep($form, $languageCode)
		;
	}

	/**
	 * What the form asks next is written on the form itself: a stored comment ends the survey, a
	 * rating stored without its comment opens the comment step, and a form nobody has answered yet
	 * keeps the revision the answer of the agent has published.
	 */
	private function resolveStep(SurveyForm $form): ?string
	{
		if ($form->commentSavedAt !== null)
		{
			return SurveyFormBuilder::STEP_COMPLETED;
		}

		return $form->answerValue === null ? null : SurveyFormBuilder::STEP_COMMENT;
	}

	private function result(?string $step, bool $published): Result
	{
		$result = new Result();
		$result->setData([
			'step' => $step,
			'published' => $published,
		]);

		return $result;
	}

	private function report(SurveyForm $form, string $step, string $reason, Result $result): void
	{
		$this->errorReporter->report($form, $step, $reason, ['errors' => $result->getErrorMessages()]);
	}
}
