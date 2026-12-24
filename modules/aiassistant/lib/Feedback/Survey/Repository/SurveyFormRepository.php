<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Repository;

use Bitrix\AiAssistant\Feedback\Survey\Config\SurveyVersion;
use Bitrix\AiAssistant\Feedback\Survey\Dto\SurveyForm;
use Bitrix\AiAssistant\Feedback\Survey\Model\SurveyFormTable;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Throwable;

/**
 * Forms of the survey delivered with answers of the agent.
 */
final class SurveyFormRepository
{
	public const ERROR_FORM_NOT_FOUND = 'SURVEY_FORM_NOT_FOUND';
	public const ERROR_FORM_NOT_ACTIVE = 'SURVEY_FORM_NOT_ACTIVE';
	public const ERROR_COMMENT_NOT_CLEARED = 'SURVEY_FORM_COMMENT_NOT_CLEARED';

	/** Key of the result data holding the ids whose comment is still there. */
	public const FAILED_IDS = 'FAILED_IDS';

	public function getByFormId(string $formId): ?SurveyForm
	{
		$row = $this->fetchRow($formId);

		return $row === null ? null : SurveyForm::fromRow($row);
	}

	public function getActiveForUser(int $userId, SurveyVersion $version): ?SurveyForm
	{
		$row = SurveyFormTable::query()
			->setSelect(['*'])
			->where('USER_ID', $userId)
			->where('SURVEY_CODE', $version->code)
			->where('SURVEY_VERSION', $version->version)
			->where('STATE', SurveyForm::STATE_ACTIVE)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : SurveyForm::fromRow($row);
	}

	public function create(SurveyForm $form): Result
	{
		return SurveyFormTable::add([
			'FORM_ID' => $form->formId,
			'USER_ID' => $form->userId,
			'SURVEY_CODE' => $form->surveyCode,
			'SURVEY_VERSION' => $form->surveyVersion,
			'CHAT_ID' => $form->chatId,
			'MESSAGE_ID' => $form->messageId,
			'BLOCK_ID' => $form->blockId,
			'RUN_ID' => $form->runId,
			'TRACE_ID' => $form->traceId,
			'STATE' => $form->state,
			'DELIVERED_AT' => $form->deliveredAt ?? new DateTime(),
			'PLATFORM' => $form->platform,
			'SURFACE' => $form->surface,
			'OS' => $form->os,
		]);
	}

	/**
	 * Writes the message the form was published in.
	 *
	 * The record of the delivery is created before the answer is assembled - the form needs its own
	 * identifier to be built with - so the message it travelled in is known only afterwards. Until
	 * then the form has no message: an answer that never reached the chat leaves the record without
	 * one, and nothing the user can read points at it.
	 */
	public function attachMessage(string $formId, int $messageId): Result
	{
		$row = $this->fetchRow($formId);
		if ($row === null)
		{
			return (new Result())->addError(new Error('Survey form is not found', self::ERROR_FORM_NOT_FOUND));
		}

		return SurveyFormTable::update((int)$row['ID'], ['MESSAGE_ID' => $messageId]);
	}

	/**
	 * Writes the rating the user has chosen.
	 *
	 * The state of the form goes with the rating: an answered form stops being the active form of
	 * the user, and a postponed one stops being postponed - a late answer is counted as any other
	 * one (AC-031).
	 */
	public function saveAnswer(string $formId, string $answerValue): Result
	{
		$row = $this->fetchRow($formId);
		if ($row === null)
		{
			return (new Result())->addError(new Error('Survey form is not found', self::ERROR_FORM_NOT_FOUND));
		}

		return SurveyFormTable::update((int)$row['ID'], [
			'ANSWER_VALUE' => $answerValue,
			'ANSWER_SAVED_AT' => new DateTime(),
			'STATE' => SurveyForm::STATE_ANSWERED,
		]);
	}

	/**
	 * Writes the comment of the user and closes the form: nothing more is asked on it.
	 *
	 * The text comes already cut to the limit of the survey - the storage knows no limit of its own.
	 */
	public function saveComment(string $formId, string $comment): Result
	{
		$row = $this->fetchRow($formId);
		if ($row === null)
		{
			return (new Result())->addError(new Error('Survey form is not found', self::ERROR_FORM_NOT_FOUND));
		}

		return SurveyFormTable::update((int)$row['ID'], [
			'COMMENT' => $comment,
			'COMMENT_SAVED_AT' => new DateTime(),
			'STATE' => SurveyForm::STATE_COMPLETED,
		]);
	}

	/**
	 * The form of the user in this chat that nobody has read yet.
	 *
	 * The reading of a chat is reported as a range of messages, so the form counts as read when the
	 * range reaches the message it lives in. A form without a message never reached the chat and is
	 * never found here.
	 */
	public function getUnshownInChat(int $userId, int $chatId, int $maxMessageId): ?SurveyForm
	{
		if ($maxMessageId <= 0)
		{
			return null;
		}

		$row = SurveyFormTable::query()
			->setSelect(['*'])
			->where('USER_ID', $userId)
			->where('CHAT_ID', $chatId)
			->where('MESSAGE_ID', '<=', $maxMessageId)
			->whereNotNull('MESSAGE_ID')
			->whereNull('FIRST_SHOWN_AT')
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : SurveyForm::fromRow($row);
	}

	/**
	 * Registers that the message with the form has been read.
	 *
	 * A form is shown once: reading the same message again, on any device, changes nothing and
	 * spends no attempt of the survey.
	 */
	public function registerShow(string $formId): Result
	{
		$row = $this->fetchRow($formId);
		if ($row === null)
		{
			return (new Result())->addError(new Error('Survey form is not found', self::ERROR_FORM_NOT_FOUND));
		}

		$form = SurveyForm::fromRow($row);
		if ($form->firstShownAt !== null)
		{
			return $this->showResult($form->state, false);
		}

		$updateResult = SurveyFormTable::update((int)$row['ID'], ['FIRST_SHOWN_AT' => new DateTime()]);
		if (!$updateResult->isSuccess())
		{
			return $updateResult;
		}

		return $this->showResult($form->state, true);
	}

	/**
	 * Moves a form the user has seen and left without an answer aside.
	 *
	 * The form is not closed: it keeps accepting a late answer, it only stops being the active form
	 * of the user, so the next successful run may offer a new one after the postponement interval.
	 */
	public function postpone(string $formId): Result
	{
		$row = $this->fetchRow($formId);
		if ($row === null)
		{
			return (new Result())->addError(new Error('Survey form is not found', self::ERROR_FORM_NOT_FOUND));
		}

		if ((string)$row['STATE'] !== SurveyForm::STATE_ACTIVE)
		{
			return (new Result())->addError(
				new Error('Survey form is not active', self::ERROR_FORM_NOT_ACTIVE),
			);
		}

		return SurveyFormTable::update((int)$row['ID'], ['STATE' => SurveyForm::STATE_POSTPONED]);
	}

	/**
	 * Closes a form nobody was ever asked.
	 *
	 * The record is written before the answer is assembled, so a form is left behind by every answer
	 * that never reached the chat and by every payload the assembly had to publish without the form
	 * block. Such a record must not stay active: an active form is exactly what stops the next
	 * successful run from offering a new one, and the user would be locked out of the survey by a
	 * question they never saw.
	 */
	public function skip(string $formId): Result
	{
		$row = $this->fetchRow($formId);
		if ($row === null)
		{
			return (new Result())->addError(new Error('Survey form is not found', self::ERROR_FORM_NOT_FOUND));
		}

		if ((string)$row['STATE'] !== SurveyForm::STATE_ACTIVE)
		{
			return (new Result())->addError(
				new Error('Survey form is not active', self::ERROR_FORM_NOT_ACTIVE),
			);
		}

		return SurveyFormTable::update((int)$row['ID'], ['STATE' => SurveyForm::STATE_SKIPPED]);
	}

	/**
	 * Closes the active forms of the user in the version, except the one given.
	 *
	 * A rated version asks nothing more, but a postponed form stays answerable (decision 12 of the
	 * ADR) and may be rated after a newer form of the same version was delivered. The newer one would
	 * then stay active for good: its answer is refused as a repeat, and an active form keeps every
	 * later survey away.
	 *
	 * @return Result data `forms` - the forms that have been closed, as they are now
	 */
	public function skipOtherActive(int $userId, string $surveyCode, int $surveyVersion, string $exceptFormId): Result
	{
		$rows = SurveyFormTable::query()
			->setSelect(['*'])
			->where('USER_ID', $userId)
			->where('SURVEY_CODE', $surveyCode)
			->where('SURVEY_VERSION', $surveyVersion)
			->where('STATE', SurveyForm::STATE_ACTIVE)
			->where('FORM_ID', '!=', $exceptFormId)
			->fetchAll()
		;

		$result = new Result();
		$closed = [];
		foreach ($rows as $row)
		{
			$updateResult = SurveyFormTable::update((int)$row['ID'], ['STATE' => SurveyForm::STATE_SKIPPED]);
			if (!$updateResult->isSuccess())
			{
				$result->addErrors($updateResult->getErrors());

				continue;
			}

			$closed[] = SurveyForm::fromRow(array_merge($row, ['STATE' => SurveyForm::STATE_SKIPPED]));
		}

		$result->setData(['forms' => $closed]);

		return $result;
	}

	/**
	 * Ids of the forms whose comment has been kept longer than the survey is allowed to keep it.
	 *
	 * The page is by the primary key, so a caller that walks the backlog in batches never re-reads
	 * what it has already gone through.
	 *
	 * @return array<int, int>
	 */
	public function getIdsWithCommentOlderThan(DateTime $threshold, int $lastId = 0, int $limit = 100): array
	{
		$rows = SurveyFormTable::query()
			->setSelect(['ID'])
			->whereNotNull('COMMENT')
			->where('COMMENT_SAVED_AT', '<=', $threshold)
			->where('ID', '>', $lastId)
			->setOrder(['ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;

		return array_map(static fn(array $row): int => (int)$row['ID'], $rows);
	}

	/**
	 * Wipes the text the user has written and the moment of writing, and leaves the form itself
	 * where it is: the counters, the state and the answer of the survey are read long after the
	 * text has to be gone.
	 *
	 * A row that kept its text is named in the data of the result under FAILED_IDS: the caller has
	 * to know which forms are still to be cleaned, not only that something went wrong.
	 *
	 * @param array<int, int> $ids
	 */
	public function clearComments(array $ids): Result
	{
		$result = new Result();
		$failedIds = [];
		foreach ($ids as $id)
		{
			try
			{
				$updateResult = SurveyFormTable::update($id, [
					'COMMENT' => null,
					'COMMENT_SAVED_AT' => null,
				]);
			}
			catch (Throwable $exception)
			{
				$failedIds[] = $id;
				$result->addError(new Error($exception->getMessage(), self::ERROR_COMMENT_NOT_CLEARED));

				continue;
			}

			if (!$updateResult->isSuccess())
			{
				$failedIds[] = $id;
				$result->addErrors($updateResult->getErrors());
			}
		}

		$result->setData([self::FAILED_IDS => $failedIds]);

		return $result;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function fetchRow(string $formId): ?array
	{
		$row = SurveyFormTable::query()
			->setSelect(['*'])
			->where('FORM_ID', $formId)
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : $row;
	}

	private function showResult(string $state, bool $isFirstShow): Result
	{
		$result = new Result();
		$result->setData([
			'state' => $state,
			'isFirstShow' => $isFirstShow,
		]);

		return $result;
	}
}
