<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\EventHandler;

use Bitrix\AiAssistant\Feedback\Survey\Dto\SurveyForm;
use Bitrix\AiAssistant\Feedback\Survey\Repository\SurveyFormRepository;
use Bitrix\AiAssistant\Feedback\Survey\Service\SurveyAnswerService;
use Bitrix\AiAssistant\Feedback\Survey\Service\SurveyBlockUpdater;
use Bitrix\AiAssistant\Feedback\Survey\Service\SurveyFormBuilder;
use Bitrix\AiAssistant\Feedback\Survey\Service\SurveySubmitErrorReporter;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\BlocksBuilder\Entity\Blocks\FormBlock;
use Bitrix\Im\V2\Message\BlocksBuilder\Entity\Blocks\Field\Buttons\RequestButton;
use Bitrix\Im\V2\Message\BlocksBuilder\Entity\Blocks\Field\FormFields\FormField;
use Bitrix\Main\Application;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Result;

/**
 * Takes the answer the user sent from the survey form.
 *
 * The event is fired for every form of every module, so the handler first has to recognize its own
 * submit: the action id is ours, the button of the message carries the identifier of a form we
 * have written down, and that form belongs to the user the event came from. Anything else is left
 * alone without an error - other modules use the same event.
 *
 * The answer is always taken: the controller of im confirms the acceptance and not the writing,
 * and the result of a subscriber never reaches the user. A failed write is therefore a successful
 * result here as well, and the failure itself is told to the analytics and to the log.
 */
final class FormSubmitHandler
{
	public const STATUS_IGNORED = 'ignored';
	public const STATUS_REJECTED = 'rejected';
	public const STATUS_NO_VALUE = 'no_value';
	public const STATUS_SAVED = 'saved';
	public const STATUS_FAILED = 'failed';

	private const MODULE_ID = 'aiassistant';

	private SurveyFormRepository $formRepository;
	private SurveyAnswerService $answerService;
	private SurveyBlockUpdater $blockUpdater;
	private SurveySubmitErrorReporter $errorReporter;

	public function __construct(
		?SurveyFormRepository $formRepository = null,
		?SurveyAnswerService $answerService = null,
		?SurveyBlockUpdater $blockUpdater = null,
		?SurveySubmitErrorReporter $errorReporter = null,
	)
	{
		$this->formRepository = $formRepository ?? new SurveyFormRepository();
		$this->answerService = $answerService ?? new SurveyAnswerService();
		$this->blockUpdater = $blockUpdater ?? new SurveyBlockUpdater();
		$this->errorReporter = $errorReporter ?? new SurveySubmitErrorReporter();
	}

	public static function handle(Event $event): EventResult
	{
		try
		{
			(new self())->process($event);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}

		return new EventResult(EventResult::SUCCESS, [], self::MODULE_ID);
	}

	/**
	 * @return Result always successful; the data tells what has been done with the submit
	 */
	public function process(Event $event): Result
	{
		if ((string)$event->getParameter('actionId') !== SurveyFormBuilder::ACTION_ID_SUBMIT)
		{
			return $this->status(self::STATUS_IGNORED);
		}

		$message = $event->getParameter('message');
		if (!$message instanceof Message)
		{
			return $this->status(self::STATUS_IGNORED);
		}

		$block = $this->readFormBlock($message, (string)$event->getParameter('blockId'));
		$actionParams = $this->readActionParams($block, (string)$event->getParameter('buttonId'));

		$formId = (string)($actionParams[SurveyFormBuilder::PARAM_FORM_ID] ?? '');
		$step = (string)($actionParams[SurveyFormBuilder::PARAM_STEP] ?? '');
		if ($formId === '')
		{
			return $this->status(self::STATUS_IGNORED);
		}

		$form = $this->formRepository->getByFormId($formId);
		if ($form === null)
		{
			return $this->status(self::STATUS_IGNORED);
		}

		// The form belongs to one user, and the event tells who has pressed the button: a submit
		// from anybody else changes nothing and is not an error of ours.
		if ($form->userId !== (int)$event->getParameter('userId'))
		{
			return $this->status(self::STATUS_REJECTED, $formId);
		}

		try
		{
			return $this->takeStep($form, $step, $this->readValues($event), $this->hasCommentField($block));
		}
		catch (\Throwable $exception)
		{
			$this->errorReporter->report(
				$form,
				$step,
				SurveySubmitErrorReporter::REASON_UNEXPECTED,
				['exception' => $exception->getMessage()],
			);

			return $this->status(self::STATUS_FAILED, $formId);
		}
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function takeStep(SurveyForm $form, string $step, array $values, bool $asksComment): Result
	{
		if ($step === SurveyFormBuilder::STEP_RATE)
		{
			return $this->takeAnswer($form, $values, $asksComment);
		}

		if ($step === SurveyFormBuilder::STEP_COMMENT)
		{
			return $this->takeComment($form, $values);
		}

		return $this->status(self::STATUS_IGNORED, $form->formId);
	}

	/**
	 * The comment travels with the rating. im sends no value for an empty field, so a question that
	 * shows the comment field and comes without its value is answered with no comment. A question
	 * published before the comment moved into it has no such field: its rating opens the comment
	 * step as it did then.
	 *
	 * @param array<string, mixed> $values
	 */
	private function takeAnswer(SurveyForm $form, array $values, bool $asksComment): Result
	{
		$value = $values[SurveyFormBuilder::FIELD_ID_RATE] ?? null;
		if (!is_string($value) || $value === '')
		{
			// Old mobile builds send the submit without the values of the fields: there is nothing
			// to store, and the form stays as it is until the user answers from another client.
			$this->reportEmptyValues($form, SurveyFormBuilder::STEP_RATE);

			return $this->status(self::STATUS_NO_VALUE, $form->formId);
		}

		$comment = null;
		if ($asksComment)
		{
			$commentValue = $values[SurveyFormBuilder::FIELD_ID_COMMENT] ?? '';
			$comment = is_string($commentValue) ? $commentValue : '';
		}

		return $this->advance(
			$this->answerService->saveAnswer($form, $value, $comment),
			$form,
			SurveyFormBuilder::STEP_RATE,
		);
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function takeComment(SurveyForm $form, array $values): Result
	{
		$value = $values[SurveyFormBuilder::FIELD_ID_COMMENT] ?? null;
		if (!is_string($value))
		{
			// The rating is already stored, so the step is closed even without a text: a form left
			// asking for a comment nobody can send would stay in the message forever.
			$this->reportEmptyValues($form, SurveyFormBuilder::STEP_COMMENT);
			$value = '';
		}

		return $this->advance(
			$this->answerService->saveComment($form, $value),
			$form,
			SurveyFormBuilder::STEP_COMMENT,
		);
	}

	/**
	 * The revision of the block follows a successful write inside the same request. A failed write
	 * leaves the block where it is: the user sees the step he has just answered and may send it
	 * again.
	 *
	 * A rating refused because the version is rated on another form, and the forms a rating has
	 * closed, ask nothing any more: they get the final revision, so no form in the chat keeps a
	 * button that changes nothing (decision 12 of the ADR).
	 */
	private function advance(Result $saveResult, SurveyForm $form, string $step): Result
	{
		if (!$saveResult->isSuccess())
		{
			return $this->status(self::STATUS_FAILED, $form->formId, $step);
		}

		$data = $saveResult->getData();
		$saved = ($data['form'] ?? null) instanceof SurveyForm ? $data['form'] : $form;

		if (($data['versionAnswered'] ?? false) === true)
		{
			$this->blockUpdater->complete($saved);
		}
		else
		{
			$this->blockUpdater->advance($saved);
		}

		foreach ($data['closedForms'] ?? [] as $closedForm)
		{
			$this->blockUpdater->complete($closedForm);
		}

		return $this->status(self::STATUS_SAVED, $form->formId, $step);
	}

	private function reportEmptyValues(SurveyForm $form, string $step): void
	{
		$this->errorReporter->report($form, $step, SurveySubmitErrorReporter::REASON_EMPTY_VALUES);
	}

	private function readFormBlock(Message $message, string $blockId): ?FormBlock
	{
		$block = $message->getBlocksBuilder()?->getBlockById($blockId);

		return $block instanceof FormBlock ? $block : null;
	}

	/**
	 * The identifier of the form travels in the parameters of the button and nowhere else: the
	 * block id is the same for every form of every user, and the event itself carries no
	 * parameters of the action.
	 *
	 * @return array<string, mixed>
	 */
	private function readActionParams(?FormBlock $block, string $buttonId): array
	{
		if ($block === null)
		{
			return [];
		}

		$button = $block->getButtonById($buttonId);
		if (!$button instanceof RequestButton)
		{
			return [];
		}

		$actionParams = $button->toArray()['actionParams'] ?? null;

		return is_array($actionParams) ? $actionParams : [];
	}

	private function hasCommentField(?FormBlock $block): bool
	{
		if ($block === null)
		{
			return false;
		}

		foreach ($block->getElements() as $field)
		{
			if ($field instanceof FormField && $field->getId() === SurveyFormBuilder::FIELD_ID_COMMENT)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function readValues(Event $event): array
	{
		$values = $event->getParameter('values');

		return is_array($values) ? $values : [];
	}

	private function status(string $status, string $formId = '', string $step = ''): Result
	{
		$result = new Result();
		$result->setData([
			'status' => $status,
			'formId' => $formId,
			'step' => $step,
		]);

		return $result;
	}
}
