<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Dto;

use Bitrix\AiAssistant\Feedback\Survey\Service\SurveyFormBuilder;

/**
 * The anonymized copy of one answer, the only thing about the survey that leaves the portal.
 *
 * The source of truth stays in the tables of the portal; the central contour gets a copy with no
 * way back to the person: the user is an anonymous key, the chat and the message are not in it at
 * all. The platform, the surface and the OS are absent as well - the portal does not know them
 * (owner decision 10). The identifier of the form travels as the idempotency key of the receiver
 * and names a form, not a person.
 *
 * The text of the comment is the one field that is not always there: it travels only for the
 * regions the version of the survey allows.
 *
 * The trace of the generation travels as well where the run had one: it names a generation and not
 * a person, and it is what ties the copy to the trace once the central receiver exists.
 */
final class SurveyAnalyticsCopyDto
{
	/**
	 * The wording of the answer of the receiver is not the wording of the form: C7 names the middle
	 * option `partial` while the block of the portal has always called it `partly`.
	 */
	private const SCORE_BY_ANSWER = [
		SurveyFormBuilder::ANSWER_YES => 'yes',
		SurveyFormBuilder::ANSWER_PARTLY => 'partial',
		SurveyFormBuilder::ANSWER_NO => 'no',
	];

	public function __construct(
		public readonly string $anonymousUserKey,
		public readonly string $surveyCode,
		public readonly int $surveyVersion,
		public readonly string $region,
		public readonly ?string $answerValue = null,
		public readonly bool $hasComment = false,
		public readonly ?string $comment = null,
		/** The idempotency key of the receiver: the pair of it and the version identifies the copy. */
		public readonly ?string $formId = null,
		/** The generation the form was handed out with: names a trace, not a person. */
		public readonly ?string $traceId = null,
		/** The language the form was asked in, as the events of the survey report it. */
		public readonly ?string $language = null,
	)
	{
	}

	/**
	 * Whether the receiver of C7 could take this copy at all. `form_id` is a part of its idempotency
	 * key and `score` is the answer itself: a copy missing either of them is not a copy the receiver
	 * could repair, and a cast would hand it `''` or `null` in a field the contract calls required.
	 */
	public function isDeliverable(): bool
	{
		return $this->formId !== null && $this->formId !== '' && $this->score() !== null;
	}

	/**
	 * The body of the request of C7. The receiver rejects a body with anything else in it, so every
	 * field that is not in the contract stays out - the optional ones are left out when empty.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws \LogicException when the copy carries no form or no answer of its own
	 */
	public function toArray(): array
	{
		if (!$this->isDeliverable())
		{
			// Sending such a body would spend a request on a 422 and leave an answer of a user
			// looking delivered. The caller is on the background queue, where this is logged.
			throw new \LogicException('Survey analytics copy carries no form identifier or no score');
		}

		$payload = [
			'form_id' => (string)$this->formId,
			'survey_code' => $this->surveyCode,
			'survey_version' => (string)$this->surveyVersion,
			'user_key' => $this->anonymousUserKey,
			'score' => $this->score(),
			'has_comment' => $this->hasComment,
			'region' => $this->region,
		];

		if ($this->comment !== null)
		{
			$payload['comment'] = $this->comment;
		}

		if ($this->language !== null && $this->language !== '')
		{
			$payload['language'] = $this->language;
		}

		if ($this->traceId !== null)
		{
			$payload['trace_id'] = $this->traceId;
		}

		return $payload;
	}

	private function score(): ?string
	{
		return self::SCORE_BY_ANSWER[(string)$this->answerValue] ?? null;
	}
}
