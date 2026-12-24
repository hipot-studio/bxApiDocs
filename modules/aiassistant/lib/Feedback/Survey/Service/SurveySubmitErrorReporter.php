<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Service;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Feedback\Survey\Analytics\SurveyAnalytics;
use Bitrix\AiAssistant\Feedback\Survey\Dto\SurveyForm;
use Bitrix\Main\DI\ServiceLocator;

/**
 * The one place where a failure that happened after the answer was accepted is written down.
 *
 * The controller of im confirms the acceptance and not the writing, and the result of the
 * subscriber never reaches the user, so a failed step is visible only here: the product analytics
 * gets the error event, the log gets the same thing with the form and the step of the submit.
 * Nothing about the answer of the user is logged - a comment never leaves the storage.
 */
final class SurveySubmitErrorReporter
{
	public const REASON_ANSWER_STORAGE = 'answer_storage';
	public const REASON_COMMENT_STORAGE = 'comment_storage';
	public const REASON_COMMENT_TRIMMED = 'comment_trimmed';
	public const REASON_STATE_MIRROR = 'state_mirror';
	public const REASON_BLOCK_UPDATE = 'block_update';
	public const REASON_EMPTY_VALUES = 'empty_values';
	public const REASON_UNEXPECTED = 'unexpected';
	/** The event of an accepted answer has not reached the product analytics. */
	public const REASON_ANALYTICS = 'analytics';

	private ?TracedLogger $logger;
	private SurveyAnalytics $analytics;

	public function __construct(?SurveyAnalytics $analytics = null, ?TracedLogger $logger = null)
	{
		$this->analytics = $analytics ?? new SurveyAnalytics();
		$this->logger = $logger;
	}

	/**
	 * @param array<string, mixed> $context anything but the text the user has written
	 */
	public function report(SurveyForm $form, string $step, string $reason, array $context = []): void
	{
		$this->log($form, $step, $reason, $context);
		$this->analytics->sendSubmitError($form, $step, $reason);
	}

	/**
	 * @param array<string, mixed> $context
	 */
	private function log(SurveyForm $form, string $step, string $reason, array $context): void
	{
		$this->getLogger()->error(
			'Feedback survey submit failed',
			array_merge(
				[
					'formId' => $form->formId,
					'step' => $step,
					'reason' => $reason,
					'userId' => $form->userId,
				],
				$context,
			),
		);
	}

	private function getLogger(): TracedLogger
	{
		return $this->logger ??= ServiceLocator::getInstance()->get(TracedLogger::class);
	}
}
