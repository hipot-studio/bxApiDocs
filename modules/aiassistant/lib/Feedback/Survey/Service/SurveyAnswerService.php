<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Service;

use Bitrix\AiAssistant\Feedback\Survey\Analytics\SurveyAnalytics;
use Bitrix\AiAssistant\Feedback\Survey\Dto\SurveyForm;
use Bitrix\AiAssistant\Feedback\Survey\Repository\SurveyFormRepository;
use Bitrix\AiAssistant\Feedback\Survey\Repository\SurveyStateRepository;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Writes the answer of the user: the rating together with the optional comment, once per form.
 *
 * The same answer arrives more than once by design: the user has the message open on two devices,
 * the client repeats a request it is not sure about, an old form is answered late. None of it may
 * produce a second record, so every step is decided under a named lock and on the row read inside
 * that lock - the form the caller holds may already be stale (AC-039, ERR-003). The rating is
 * locked over the user and the version, because a version is rated once however many forms of it
 * the user holds; the comment is locked over the form it belongs to.
 *
 * The rating and the comment come in one submit but are two independent writes: a comment that
 * fails to be stored leaves the rating where it is, and the form asks for the comment alone so the
 * user can send it again (ERR-002).
 */
class SurveyAnswerService
{
	public const ERROR_FORM_NOT_FOUND = 'SURVEY_FORM_NOT_FOUND';
	public const ERROR_ANSWER_VALUE_INVALID = 'SURVEY_ANSWER_VALUE_INVALID';
	public const ERROR_LOCK_NOT_ACQUIRED = 'SURVEY_FORM_LOCK_NOT_ACQUIRED';
	public const ERROR_ANSWER_NOT_SAVED = 'SURVEY_ANSWER_NOT_SAVED';
	public const ERROR_COMMENT_STORAGE_FAILED = 'SURVEY_COMMENT_STORAGE_FAILED';

	private const LOCK_PREFIX = 'aiassistant_feedback_survey_';
	private const USER_LOCK_PREFIX = 'aiassistant_feedback_survey_user_';
	private const LOCK_TIMEOUT = 5;

	private const ANSWER_VALUES = [
		SurveyFormBuilder::ANSWER_YES,
		SurveyFormBuilder::ANSWER_PARTLY,
		SurveyFormBuilder::ANSWER_NO,
	];

	private SurveyFormRepository $formRepository;
	private SurveyStateRepository $stateRepository;
	private SurveySubmitErrorReporter $errorReporter;
	private SurveyAnalytics $analytics;
	private SurveyAnalyticsCopyService $analyticsCopyService;

	public function __construct(
		?SurveyFormRepository $formRepository = null,
		?SurveyStateRepository $stateRepository = null,
		?SurveySubmitErrorReporter $errorReporter = null,
		?SurveyAnalytics $analytics = null,
		?SurveyAnalyticsCopyService $analyticsCopyService = null,
	)
	{
		$this->formRepository = $formRepository ?? new SurveyFormRepository();
		$this->stateRepository = $stateRepository ?? new SurveyStateRepository();
		$this->errorReporter = $errorReporter ?? new SurveySubmitErrorReporter();
		$this->analytics = $analytics ?? new SurveyAnalytics();
		$this->analyticsCopyService = $analyticsCopyService ?? new SurveyAnalyticsCopyService();
	}

	/**
	 * The question of the form: the rating and the comment sent with it.
	 *
	 * The comment is written only together with the rating it came with: a repeated submit and a
	 * rating refused for the version write no text either. An empty comment still closes the form,
	 * so the rating alone completes the survey. A null comment leaves the form waiting for the
	 * comment step - the way of the forms published with the comment as a step of its own.
	 *
	 * @return Result data `form` - the state of the form after the call, `saved` - whether this very
	 *                call was the one that wrote the rating, `versionAnswered` - whether the rating
	 *                was refused because the version is rated on another form, `closedForms` - the
	 *                other forms of the version the rating has closed, `trimmed` - whether the
	 *                comment was cut to the limit
	 */
	public function saveAnswer(SurveyForm $form, string $value, ?string $comment = null): Result
	{
		if (!in_array($value, self::ANSWER_VALUES, true))
		{
			return (new Result())->addError(
				new Error('Unknown survey answer value', self::ERROR_ANSWER_VALUE_INVALID),
			);
		}

		$trimmed = false;
		$result = $this->underLock(
			$form,
			SurveyFormBuilder::STEP_RATE,
			self::versionLockKey($form->userId, $form->surveyCode, $form->surveyVersion),
			function (SurveyForm $stored) use ($value, $comment, &$trimmed): Result {
				if ($stored->answerValue !== null)
				{
					// The answer of the first client is the answer of the form: the second one is
					// told the current state and writes nothing (AC-039).
					return $this->stateResult($stored, false);
				}

				if ($this->isVersionAlreadyAnswered($stored))
				{
					// The rating of this user in this version of the survey is already given, on
					// another form: a postponed form stays answerable (decision 12 of the ADR), so a
					// late answer may arrive after the form that replaced it was already answered.
					// One answer per user and version is what the analytics and the state are built
					// on, so the second one is taken from the user and written nowhere.
					return $this->stateResult($stored, false, versionAnswered: true);
				}

				$saveResult = $this->storeAnswer($stored, $value);
				if (!$saveResult->isSuccess())
				{
					$this->report(
						$stored,
						SurveyFormBuilder::STEP_RATE,
						SurveySubmitErrorReporter::REASON_ANSWER_STORAGE,
						$saveResult,
					);

					return $saveResult;
				}

				$this->mirrorAnswerToState($stored, $value);
				$closedForms = $this->closeOtherActiveForms($stored);
				if ($comment !== null)
				{
					// A comment that failed to be stored is reported inside and leaves the form
					// answered: the rating goes on to the analytics, the form to the comment step.
					$commentResult = $this->writeComment($stored, SurveyFormBuilder::STEP_RATE, $comment);
					$trimmed = $commentResult->getData()['trimmed'] ?? false;
				}

				$saved = $this->reread($stored);
				$this->analytics->sendAnswer($saved, $value, $saved->hasComment());
				if ($saved->hasComment())
				{
					$this->analytics->sendCommentSubmit($saved);
				}
				$this->analyticsCopyService->schedule($saved);

				return $this->stateResult($saved, true, closedForms: $closedForms);
			},
		);

		$result->setData(array_merge($result->getData(), ['trimmed' => $trimmed]));

		return $result;
	}

	/**
	 * The comment step of a form whose rating is stored without its comment: the comment failed to
	 * be stored, or the form was published with the comment as a step of its own.
	 *
	 * @return Result data `form` - the state of the form after the call, `saved` - whether this very
	 *                call was the one that wrote the comment, `trimmed` - whether the text was cut
	 */
	public function saveComment(SurveyForm $form, string $comment): Result
	{
		$trimmed = false;
		$result = $this->underLock(
			$form,
			SurveyFormBuilder::STEP_COMMENT,
			self::LOCK_PREFIX . $form->formId,
			function (SurveyForm $stored) use ($comment, &$trimmed): Result {
				if ($stored->commentSavedAt !== null)
				{
					return $this->stateResult($stored, false);
				}

				if ($stored->answerValue === null)
				{
					// The comment step is published only after a stored rating: a comment without one
					// would complete a form nobody has rated.
					$refused = (new Result())->addError(
						new Error('Survey comment without a stored answer', self::ERROR_ANSWER_NOT_SAVED),
					);
					$this->report(
						$stored,
						SurveyFormBuilder::STEP_COMMENT,
						SurveySubmitErrorReporter::REASON_UNEXPECTED,
						$refused,
					);

					return $refused;
				}

				$saveResult = $this->writeComment($stored, SurveyFormBuilder::STEP_COMMENT, $comment);
				if (!$saveResult->isSuccess())
				{
					return $saveResult;
				}

				$trimmed = $saveResult->getData()['trimmed'];

				$saved = $this->reread($stored);
				if ($saved->hasComment())
				{
					$this->analytics->sendCommentSubmit($saved);
				}
				$this->analyticsCopyService->schedule($saved);

				return $this->stateResult($saved, true);
			},
		);

		$result->setData(array_merge($result->getData(), ['trimmed' => $trimmed]));

		return $result;
	}

	/**
	 * The limit of the survey is cut here and nowhere else - im knows nothing about it, and the
	 * user knows about it only from the label of the field. A text longer than the limit is stored
	 * cut and the answer stays successful: the comment of the user is worth more than its tail.
	 * A text of nothing but whitespace is stored empty: the survey counts it as no comment at all.
	 *
	 * @return array{0: string, 1: bool} the text to store and whether it was cut
	 */
	private function normalizeComment(string $comment): array
	{
		if (trim($comment) === '')
		{
			return ['', false];
		}

		if (mb_strlen($comment) <= SurveyFormBuilder::COMMENT_MAX_LENGTH)
		{
			return [$comment, false];
		}

		return [mb_substr($comment, 0, SurveyFormBuilder::COMMENT_MAX_LENGTH), true];
	}

	/**
	 * A failed write leaves the rating where it is: the form asks for the comment alone and the
	 * user may send it again (ERR-002). The trimming is reported only for a text that is stored,
	 * under the step of the submit that has stored it.
	 *
	 * @return Result data `trimmed` - whether the stored text was cut to the limit
	 */
	private function writeComment(SurveyForm $form, string $step, string $comment): Result
	{
		[$text, $trimmed] = $this->normalizeComment($comment);

		try
		{
			$saveResult = $this->storeComment($form, $text);
		}
		catch (\Throwable $exception)
		{
			// The ORM throws on a failed query. Only the class goes further: the message of the
			// database may quote the text of the user.
			$saveResult = (new Result())->addError(
				new Error(
					'Unable to store survey comment: ' . $exception::class,
					self::ERROR_COMMENT_STORAGE_FAILED,
				),
			);
		}

		if (!$saveResult->isSuccess())
		{
			$this->report(
				$form,
				SurveyFormBuilder::STEP_COMMENT,
				SurveySubmitErrorReporter::REASON_COMMENT_STORAGE,
				$saveResult,
			);

			return $saveResult;
		}

		if ($trimmed)
		{
			$this->errorReporter->report(
				$form,
				$step,
				SurveySubmitErrorReporter::REASON_COMMENT_TRIMMED,
				['length' => mb_strlen($comment), 'limit' => SurveyFormBuilder::COMMENT_MAX_LENGTH],
			);
		}

		return (new Result())->setData(['trimmed' => $trimmed]);
	}

	protected function storeAnswer(SurveyForm $form, string $value): Result
	{
		return $this->formRepository->saveAnswer($form->formId, $value);
	}

	protected function storeComment(SurveyForm $form, string $comment): Result
	{
		return $this->formRepository->saveComment($form->formId, $comment);
	}

	/**
	 * The answer is stored twice: on the form it was given on and on the state of the user in the
	 * version that form belongs to. The state is what stops the survey from being offered again
	 * (AC-030) and what tells a late answer from the first one, so the mirroring follows the form
	 * and not the configuration: a form outlives the version it was built under, and an answer that
	 * went nowhere but the form would let the same version be rated a second time.
	 */
	private function mirrorAnswerToState(SurveyForm $form, string $value): void
	{
		// The state keeps the first answer of the user in this version: a late answer on an older
		// form may not overwrite the rating the user has already given (decision 12 of the ADR).
		$state = $this->stateRepository->getByCode($form->userId, $form->surveyCode, $form->surveyVersion);
		if ($state !== null && $state->answerValue !== null)
		{
			return;
		}

		$mirrorResult = $this->stateRepository->saveAnswerByCode(
			$form->userId,
			$form->surveyCode,
			$form->surveyVersion,
			$value,
		);
		if (!$mirrorResult->isSuccess())
		{
			$this->report(
				$form,
				SurveyFormBuilder::STEP_RATE,
				SurveySubmitErrorReporter::REASON_STATE_MIRROR,
				$mirrorResult,
			);
		}
	}

	/**
	 * A late answer on a postponed form may come after a newer form of the version was delivered.
	 * The version is rated now, so the newer form asks nothing any more and must stop being the open
	 * form of the user. The rating lock is the one the delivery takes, so no form of the version is
	 * delivered while this runs.
	 *
	 * @return array<int, SurveyForm> the forms that have been closed
	 */
	private function closeOtherActiveForms(SurveyForm $form): array
	{
		$closeResult = $this->formRepository->skipOtherActive(
			$form->userId,
			$form->surveyCode,
			$form->surveyVersion,
			$form->formId,
		);
		if (!$closeResult->isSuccess())
		{
			$this->report(
				$form,
				SurveyFormBuilder::STEP_RATE,
				SurveySubmitErrorReporter::REASON_UNEXPECTED,
				$closeResult,
			);
		}

		return $closeResult->getData()['forms'] ?? [];
	}

	/**
	 * Whether the user has already rated this version of the survey - on this form or on any other
	 * one of the same version.
	 */
	private function isVersionAlreadyAnswered(SurveyForm $form): bool
	{
		$state = $this->stateRepository->getByCode($form->userId, $form->surveyCode, $form->surveyVersion);

		return $state !== null && $state->answerValue !== null;
	}

	/**
	 * The rating is locked over the user and the version and not over the form: the forms of one
	 * version replace one another, the old ones stay answerable, and the answer that must happen
	 * once is the answer of the user to the survey. The delivery of a new form takes the same lock,
	 * so a rating and a new form of one version never cross each other.
	 */
	public static function versionLockKey(int $userId, string $surveyCode, int $surveyVersion): string
	{
		return self::USER_LOCK_PREFIX
			. $userId
			. '_' . substr(md5($surveyCode), 0, 8)
			. '_' . $surveyVersion
		;
	}

	/**
	 * A named lock belongs to a database session, so a test shows two requests crossing each other
	 * only by taking the lock from a session of its own.
	 */
	protected function getLockConnection(): Connection
	{
		return Application::getConnection();
	}

	/**
	 * @param \Closure(SurveyForm): Result $write
	 */
	private function underLock(SurveyForm $form, string $step, string $lockKey, \Closure $write): Result
	{
		$connection = $this->getLockConnection();

		if (!$connection->lock($lockKey, self::LOCK_TIMEOUT))
		{
			$result = (new Result())->addError(
				new Error('Unable to acquire survey form lock', self::ERROR_LOCK_NOT_ACQUIRED),
			);
			$this->report($form, $step, SurveySubmitErrorReporter::REASON_UNEXPECTED, $result);

			return $result;
		}

		try
		{
			$stored = $this->formRepository->getByFormId($form->formId);
			if ($stored === null)
			{
				$result = (new Result())->addError(
					new Error('Survey form is not found', self::ERROR_FORM_NOT_FOUND),
				);
				$this->report($form, $step, SurveySubmitErrorReporter::REASON_UNEXPECTED, $result);

				return $result;
			}

			return $write($stored);
		}
		finally
		{
			$connection->unlock($lockKey);
		}
	}

	private function reread(SurveyForm $form): SurveyForm
	{
		return $this->formRepository->getByFormId($form->formId) ?? $form;
	}

	/**
	 * @param array<int, SurveyForm> $closedForms
	 */
	private function stateResult(
		SurveyForm $form,
		bool $saved,
		bool $versionAnswered = false,
		array $closedForms = [],
	): Result
	{
		$result = new Result();
		$result->setData([
			'form' => $form,
			'saved' => $saved,
			'versionAnswered' => $versionAnswered,
			'closedForms' => $closedForms,
		]);

		return $result;
	}

	private function report(SurveyForm $form, string $step, string $reason, Result $result): void
	{
		$this->errorReporter->report($form, $step, $reason, ['errors' => $result->getErrorMessages()]);
	}
}
