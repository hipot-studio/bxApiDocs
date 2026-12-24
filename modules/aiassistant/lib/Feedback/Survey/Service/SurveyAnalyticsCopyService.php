<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Service;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Feedback\Survey\Analytics\SurveyAnalytics;
use Bitrix\AiAssistant\Feedback\Survey\Config\SurveyVersion;
use Bitrix\AiAssistant\Feedback\Survey\Config\SurveyVersionProvider;
use Bitrix\AiAssistant\Feedback\Survey\Dto\SurveyAnalyticsCopyDto;
use Bitrix\AiAssistant\Feedback\Survey\Dto\SurveyForm;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Sends the anonymized copy of an answer to the central analytics contour.
 *
 * The copy is never on the path of the user: the answer is already stored when the copy is put on
 * the background queue, and an unreachable receiver changes nothing the user can see (AC-044).
 * The synchronous part is therefore as cheap as the sending of message votes - it only assembles
 * the copy and enqueues it.
 *
 * The text of the comment is added only for the regions the version of the survey allows; for
 * every other region the copy says that a comment exists and nothing about what is in it.
 */
class SurveyAnalyticsCopyService
{
	public const REASON_RECEIVER_NOT_CONFIGURED = 'receiver not configured';

	private SurveyVersionProvider $versionProvider;
	private SurveyAnalytics $analytics;

	public function __construct(
		?SurveyVersionProvider $versionProvider = null,
		?SurveyAnalytics $analytics = null,
	)
	{
		$this->versionProvider = $versionProvider ?? new SurveyVersionProvider();
		$this->analytics = $analytics ?? new SurveyAnalytics();
	}

	/**
	 * Cheap synchronous entry point: assembles the copy and puts the sending on the background
	 * queue, so the answer of the user never waits for the central contour.
	 */
	public function schedule(SurveyForm $form): void
	{
		if ($form->answerValue === null)
		{
			return;
		}

		// A copy the receiver would refuse is not worth a background job: it would spend a run to
		// end in the log. The assembled copy answers that itself.
		$copy = $this->build($form);
		if (!$copy->isDeliverable())
		{
			return;
		}

		$this->enqueue([$this, 'submit'], [$copy]);
	}

	/**
	 * Body of the background job. It runs detached from the request of the user and must never
	 * throw: a failure of the receiver is written to the log and ends there.
	 */
	public function submit(SurveyAnalyticsCopyDto $copy): void
	{
		try
		{
			$this->send($copy);
		}
		catch (\Throwable $throwable)
		{
			$this->getTracedLogger()->error(sprintf(
				'SurveyAnalyticsCopyService failed to send the copy of a survey answer. '
				. 'Survey: %s v%d. Error: %s',
				$copy->surveyCode,
				$copy->surveyVersion,
				$throwable->getMessage(),
			));
		}
	}

	public function build(SurveyForm $form): SurveyAnalyticsCopyDto
	{
		$hasComment = $form->hasComment();

		return new SurveyAnalyticsCopyDto(
			anonymousUserKey: $this->analytics->anonymousKey($form->userId),
			surveyCode: $form->surveyCode,
			surveyVersion: $form->surveyVersion,
			region: $this->analytics->getRegion(),
			answerValue: $form->answerValue,
			hasComment: $hasComment,
			comment: $hasComment && $this->isCommentAllowed($form) ? $form->comment : null,
			formId: $form->formId,
			traceId: $form->traceId,
			language: $this->analytics->getLanguageCode($form->userId),
		);
	}

	/**
	 * The transport of the copy.
	 *
	 * The receiver of the central contour is not agreed yet: neither of the two endpoints of the
	 * module fits - one is the feedback of a message and one is the FORM-01 contract, and neither
	 * takes the answer of a survey. Until the contract exists the copy is assembled and goes
	 * nowhere, and every such copy says so in the log with a warning, so a stand shows the answers
	 * that did not leave. This method is the only place that changes when the receiver appears.
	 *
	 * @return bool whether the copy has been handed over
	 */
	protected function send(SurveyAnalyticsCopyDto $copy): bool
	{
		$this->getTracedLogger()->warning(
			'Feedback survey analytics copy is not sent',
			[
				'reason' => self::REASON_RECEIVER_NOT_CONFIGURED,
				'formId' => $copy->formId,
				'surveyCode' => $copy->surveyCode,
				'surveyVersion' => $copy->surveyVersion,
			],
		);

		return false;
	}

	/**
	 * Seam for tests: puts a callable on the background queue of the application.
	 *
	 * @param array<int, mixed> $parameters
	 */
	protected function enqueue(callable $callback, array $parameters): void
	{
		Application::getInstance()->addBackgroundJob($callback, $parameters);
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	/**
	 * A form that has outlived its version takes its comment nowhere: the rule of the region is a
	 * rule of the version, and the configuration of another version says nothing about this one.
	 */
	private function isCommentAllowed(SurveyForm $form): bool
	{
		$version = $this->versionProvider->getActive();
		if (!$this->isVersionOf($version, $form))
		{
			return false;
		}

		return $version->allowsRegion($this->analytics->getRegion());
	}

	/**
	 * @phpstan-assert-if-true !null $version
	 */
	private function isVersionOf(?SurveyVersion $version, SurveyForm $form): bool
	{
		return $version !== null
			&& $version->code === $form->surveyCode
			&& $version->version === $form->surveyVersion;
	}
}
