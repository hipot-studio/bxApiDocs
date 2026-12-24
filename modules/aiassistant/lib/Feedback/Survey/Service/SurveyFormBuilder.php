<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Service;

use Bitrix\AiAssistant\Feedback\Survey\Dto\SurveyForm;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockItem;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Field\Buttons;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Field\Buttons\ButtonLine;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Field\Buttons\RequestButton;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Field\FormFields;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Field\FormFields\MultilineTextField;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Field\FormFields\RadioField;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

/**
 * The revisions of the one block the survey lives in: the question with the rating and an optional
 * comment, the thank-you text and the comment step on its own. The last one follows a rating whose
 * comment failed to be stored, and the rating of a form published before the comment moved into
 * the question.
 *
 * All three carry the same block id, because they are revisions of a single block and not three
 * blocks: the answer publishes the first one, and every later step replaces the content of that
 * same block in the already published message.
 *
 * The revisions are built on what the form block of im can do today. The rating is a `radio` field
 * with one submit button next to it - the block accepts exactly one button and it has to be a
 * request button, so the three answers cannot be three buttons. Nothing here uses a length limit
 * or a preselected value: the limit of the comment is cut by the subscriber of the module, and the
 * answer the user has already given is told in words in the label of the comment field.
 */
final class SurveyFormBuilder
{
	public const BLOCK_ID = 'agentFeedbackSurvey';

	public const FIELD_ID_RATE = 'agentFeedbackSurveyRate';
	public const FIELD_ID_COMMENT = 'agentFeedbackSurveyComment';
	public const BUTTON_ID_SUBMIT = 'agentFeedbackSurveySubmit';

	public const ACTION_ID_SUBMIT = 'agentFeedbackSurveySubmit';

	public const PARAM_FORM_ID = 'formId';
	public const PARAM_STEP = 'step';

	public const STEP_RATE = 'rate';
	public const STEP_COMMENT = 'comment';
	public const STEP_COMPLETED = 'completed';

	public const ANSWER_YES = 'yes';
	public const ANSWER_PARTLY = 'partly';
	public const ANSWER_NO = 'no';

	/** The limit the subscriber of the answer cuts the comment by; im knows nothing about it. */
	public const COMMENT_MAX_LENGTH = 2000;

	private const PHRASE_PREFIX = 'AIASSISTANT_FEEDBACK_SURVEY_';

	/** The language the phrases are written in; the last thing between the block and an empty label. */
	private const SOURCE_LANGUAGE_ID = 'ru';

	/**
	 * The portal language ids behind the few BCP 47 tags LanguageDirectiveBuilder normalizes: the
	 * phrases live under the portal ids, so those tags are turned back before the lookup.
	 */
	private const LANGUAGE_ID_BY_TAG = [
		'pt-br' => 'br',
		'kk' => 'kz',
		'zh-cn' => 'sc',
		'zh-tw' => 'tc',
		'uk' => 'ua',
		'vi' => 'vn',
	];

	private const ANSWER_PHRASE_KEYS = [
		self::ANSWER_YES => self::PHRASE_PREFIX . 'ANSWER_YES',
		self::ANSWER_PARTLY => self::PHRASE_PREFIX . 'ANSWER_PARTLY',
		self::ANSWER_NO => self::PHRASE_PREFIX . 'ANSWER_NO',
	];

	/**
	 * The question: the three answers and the optional comment under them, sent by one button.
	 *
	 * The comment is not required - im sends no value for an empty field, and the rating alone
	 * completes the form.
	 */
	public function buildRateStep(SurveyForm $form, string $languageCode): BlockItem
	{
		$fields = FormFields::create()
			->addField(
				RadioField::create(
					self::FIELD_ID_RATE,
					$this->phrase('RATE_LABEL', $languageCode),
					$this->rateOptions($languageCode),
				),
			)
			->addField(
				MultilineTextField::create(
					self::FIELD_ID_COMMENT,
					$this->phrase('COMMENT_LABEL_OPTIONAL', $languageCode),
					$this->phrase('COMMENT_PLACEHOLDER', $languageCode),
				),
			)
		;

		return BlockItem::createFormBlock(
			$fields,
			$this->submitButton($form, self::STEP_RATE, $languageCode),
			self::BLOCK_ID,
		);
	}

	/**
	 * The comment on its own, for a rating that is stored while its comment is not: the user gets
	 * the chance to send the text again (ERR-002). Forms published before the comment moved into the
	 * question also reach this step after the rating.
	 *
	 * The answer already given is repeated in the label - the block has no way of showing a
	 * chosen option, and without the repetition the user would not know what the comment is about.
	 * The same label carries the length limit in words, because im has no limit of its own.
	 */
	public function buildCommentStep(SurveyForm $form, string $languageCode): BlockItem
	{
		$fields = FormFields::create()->addField(
			MultilineTextField::create(
				self::FIELD_ID_COMMENT,
				$this->commentLabel($form, $languageCode),
				$this->phrase('COMMENT_PLACEHOLDER', $languageCode),
			),
		);

		return BlockItem::createFormBlock(
			$fields,
			$this->submitButton($form, self::STEP_COMMENT, $languageCode),
			self::BLOCK_ID,
		);
	}

	/**
	 * The end of the survey: nothing is asked any more, so the revision is a plain text block under
	 * the id of the form - the fields and the button of the previous step go away with it.
	 */
	public function buildCompletedStep(string $languageCode): BlockItem
	{
		return BlockItem::createTextBlock(
			$this->phrase('COMPLETED_TEXT', $languageCode),
			null,
			self::BLOCK_ID,
		);
	}

	/**
	 * @return array<int, array{id: string, label: string}>
	 */
	private function rateOptions(string $languageCode): array
	{
		$options = [];
		foreach (self::ANSWER_PHRASE_KEYS as $value => $phraseKey)
		{
			$options[] = [
				'id' => $value,
				'label' => (string)$this->message($phraseKey, $languageCode),
			];
		}

		return $options;
	}

	/**
	 * The one button every asking revision has. Which form and which step the submit belongs to is
	 * written into the parameters of the button: the block id is the same for every form of every
	 * user, so it names nothing on its own.
	 */
	private function submitButton(SurveyForm $form, string $step, string $languageCode): Buttons
	{
		$button = RequestButton::create(
			$this->phrase('SUBMIT_BUTTON', $languageCode),
			self::ACTION_ID_SUBMIT,
			null,
			[
				self::PARAM_FORM_ID => $form->formId,
				self::PARAM_STEP => $step,
			],
			false,
			self::BUTTON_ID_SUBMIT,
		);

		return Buttons::create()->addButtonLine(ButtonLine::create()->addButton($button));
	}

	private function commentLabel(SurveyForm $form, string $languageCode): string
	{
		$answerPhraseKey = self::ANSWER_PHRASE_KEYS[(string)$form->answerValue] ?? null;
		if ($answerPhraseKey === null)
		{
			return $this->phrase('COMMENT_LABEL_PLAIN', $languageCode);
		}

		return (string)$this->message(
			self::PHRASE_PREFIX . 'COMMENT_LABEL',
			$languageCode,
			['#ANSWER#' => (string)$this->message($answerPhraseKey, $languageCode)],
		);
	}

	private function phrase(string $key, string $languageCode): string
	{
		return (string)$this->message(self::PHRASE_PREFIX . $key, $languageCode);
	}

	/**
	 * A phrase in the language of the answer, falling back to the language of the request and then
	 * to the language the phrases are written in: an empty label or an empty button title is refused
	 * by im and would cost the answer the whole form.
	 *
	 * The survey is shown in the locales its configuration lists, so the last fallback is a guard
	 * and not the ordinary way things work.
	 *
	 * @param array<string, string>|null $replace
	 */
	private function message(string $code, string $languageCode, ?array $replace = null): ?string
	{
		$languageId = $this->resolveLanguageId($languageCode);
		$message = $languageId === '' ? null : Loc::getMessage($code, $replace, $languageId);

		return $message
			?? Loc::getMessage($code, $replace)
			?? Loc::getMessage($code, $replace, self::SOURCE_LANGUAGE_ID)
		;
	}

	private function resolveLanguageId(string $languageCode): string
	{
		$tag = mb_strtolower(trim($languageCode));

		return self::LANGUAGE_ID_BY_TAG[$tag] ?? $tag;
	}
}
