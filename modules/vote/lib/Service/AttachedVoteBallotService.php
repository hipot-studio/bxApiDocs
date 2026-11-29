<?php

namespace Bitrix\Vote\Service;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Vote\Attach;
use Bitrix\Vote\Attachment\ImMessageConnector;
use Bitrix\Vote\Config\Feature\PollsLifecycleFlag;
use Bitrix\Vote\Event;
use Bitrix\Vote\Integration\Im\PollStateService;
use Bitrix\Vote\User;
use Bitrix\Vote\QuestionTypes;
use Bitrix\Vote\Vote;

/**
 * Votes on the path vote.AttachedVote.vote. The rules of the own answer live here, not in the core:
 * the core is shared with the old entries of voting, which keep their behavior.
 */
final class AttachedVoteBallotService
{
	private const MAX_LENGTH = 250;

	/**
	 * @param Attach $attach Attached poll.
	 * @param array $ballot Chosen answers: [questionId => answerId[] | answerId].
	 * @param array $message Texts of the answers: [questionId => [answerId => string]].
	 * @param string $actionUuid Frontend uid to send in push.
	 * @return Result
	 */
	public function vote(
		Attach $attach,
		array $ballot,
		array $message,
		string $actionUuid = '',
		?int $expectedCycleVersion = null,
	): Result
	{
		if ($attach->getConnector() instanceof ImMessageConnector
			&& !PollStateService::isBallotWrite((int)$attach->getVoteId()))
		{
			return PollStateService::writeBallot(
				$attach,
				(int)User::getCurrent()->getId(),
				$expectedCycleVersion,
				fn(Attach $fresh): Result => $this->vote($fresh, $ballot, $message, $actionUuid),
				$actionUuid,
			);
		}
		$isChat = $attach->getConnector() instanceof ImMessageConnector;
		// isFinished compares DATE_END with the PHP time, LAMP with the database time: either one finishes the poll.
		if (
			$isChat
			&& Feature::isEnabled(PollsLifecycleFlag::class)
			&& ($attach->isFinished() || $attach['LAMP'] !== 'green')
		)
		{
			return $this->refuse('VOTE_FINISHED', 'VOTE_ERROR_FINISHED');
		}

		$ownAnswerId = $attach->getOwnAnswerId();
		$questions = is_array($attach['QUESTIONS']) ? $attach['QUESTIONS'] : [];

		$ownTextResult = $this->checkOwnAnswer($questions, $ballot, $message, $ownAnswerId);
		if (!$ownTextResult->isSuccess())
		{
			return $ownTextResult;
		}

		$data = ['BALLOT' => $ballot];
		if ($ownTextResult->getData())
		{
			$data['MESSAGE'] = $ownTextResult->getData();
		}
		$request = [Event::EVENT_FIELD_NAME => [$attach->getAttachId() => $data]];

		if ($isChat)
		{
			$ballotResult = $this->checkBallot($attach, $request);
			if (!$ballotResult->isSuccess())
			{
				return $ballotResult;
			}
		}

		$result = new Result();
		if (!$attach->voteFor($request, $actionUuid, (int)$ownAnswerId))
		{
			$result->addErrors($attach->getErrors() ?: [new Error('VOTE_CONTROLLER_ATTACH_VOTE_DEFAULT_ERROR')]);
		}

		return $result;
	}

	/**
	 * Returns the normalized text of the own answer in the data: [questionId => [ownAnswerId => text]].
	 */
	private function checkOwnAnswer(array $questions, array $ballot, array $message, ?int $ownAnswerId): Result
	{
		$chosen = $this->getChosenAnswers($questions, $ballot);
		$ownQuestionId = $ownAnswerId === null ? null : $this->findQuestionId($questions, $ownAnswerId);
		$isOwnChosen = $ownQuestionId !== null && isset($chosen[$ownQuestionId][$ownAnswerId]);

		foreach ($message as $questionId => $texts)
		{
			if (!is_array($texts))
			{
				return $this->refuse('OWN_ANSWER_INVALID', 'VOTE_OWN_ANSWER_ERROR_INVALID');
			}
			foreach (array_keys($texts) as $answerId)
			{
				if (!$isOwnChosen || $questionId !== $ownQuestionId || $answerId !== $ownAnswerId)
				{
					return $this->refuse('OWN_ANSWER_NOT_ALLOWED', 'VOTE_OWN_ANSWER_ERROR_NOT_ALLOWED');
				}
			}
		}

		if ($ownAnswerId !== null)
		{
			foreach ($questions as $questionId => $question)
			{
				$isSingleChoice = in_array(
					(int)$question['FIELD_TYPE'],
					[QuestionTypes::RADIO, QuestionTypes::DROPDOWN],
					true,
				);
				if ($isSingleChoice && count($chosen[$questionId] ?? []) > 1)
				{
					return $this->refuse('OWN_ANSWER_SINGLE_CHOICE', 'VOTE_OWN_ANSWER_ERROR_SINGLE_CHOICE');
				}
			}
		}

		if (!$isOwnChosen)
		{
			return new Result();
		}

		// An old client votes for the own answer without sending any text.
		if ($message === [])
		{
			return new Result();
		}

		$text = $message[$ownQuestionId][$ownAnswerId] ?? null;
		if ($text === null)
		{
			return $this->refuse('OWN_ANSWER_EMPTY', 'VOTE_OWN_ANSWER_ERROR_EMPTY');
		}

		$text = is_string($text) ? $this->normalizeText($text) : null;
		if ($text === null)
		{
			return $this->refuse('OWN_ANSWER_INVALID', 'VOTE_OWN_ANSWER_ERROR_INVALID');
		}
		if ($text === '')
		{
			return $this->refuse('OWN_ANSWER_EMPTY', 'VOTE_OWN_ANSWER_ERROR_EMPTY');
		}
		if (mb_strlen($text, 'UTF-8') > self::MAX_LENGTH)
		{
			return $this->refuse(
				'OWN_ANSWER_TOO_LONG',
				'VOTE_OWN_ANSWER_ERROR_TOO_LONG',
				['#MAX#' => self::MAX_LENGTH],
			);
		}

		return (new Result())->setData([$ownQuestionId => [$ownAnswerId => $text]]);
	}

	/**
	 * Answers that do not belong to their question are dropped, the way Event::check() drops them.
	 *
	 * @return array<int, array<int, true>>
	 */
	private function getChosenAnswers(array $questions, array $ballot): array
	{
		$chosen = [];
		foreach ($ballot as $questionId => $answerIds)
		{
			$answers = $questions[$questionId]['ANSWERS'] ?? null;
			if (!is_array($answers))
			{
				continue;
			}
			foreach (is_array($answerIds) ? $answerIds : [$answerIds] as $answerId)
			{
				if ((is_int($answerId) || is_string($answerId)) && isset($answers[$answerId]))
				{
					$chosen[$questionId][(int)$answerId] = true;
				}
			}
		}

		return $chosen;
	}

	private function findQuestionId(array $questions, int $answerId): ?int
	{
		foreach ($questions as $questionId => $question)
		{
			if (isset($question['ANSWERS'][$answerId]))
			{
				return (int)$questionId;
			}
		}

		return null;
	}

	/**
	 * The core deletes the previous vote before it checks the ballot, so a ballot that the core would refuse
	 * is refused here with the errors of the core.
	 */
	private function checkBallot(Attach $attach, array $request): Result
	{
		$result = new Result();
		$voteId = (int)$attach->getVoteId();
		if ($voteId <= 0)
		{
			return $result;
		}

		$event = new Event(Vote::loadFromId($voteId));
		$event->check(Event::getDataFromRequest($attach->getAttachId(), $request) ?? []);

		return $result->addErrors($event->getErrors());
	}

	/**
	 * Line breaks and separators become a space, other control characters, bidirectional controls,
	 * ZWSP and BOM are removed, Unicode spaces and NBSP are trimmed at the edges.
	 *
	 * @return string|null null for a text that is not valid UTF-8.
	 */
	private function normalizeText(string $text): ?string
	{
		if (!mb_check_encoding($text, 'UTF-8'))
		{
			return null;
		}

		$text = preg_replace('/\r\n|[\r\n\t\x{2028}\x{2029}\x{0085}]/u', ' ', $text);
		$text =
			$text === null
				? null
				: preg_replace(
					'/[\p{Cc}\x{061C}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u',
					'',
					$text,
				)
		;

		// The lookbehind starts the trailing match only at the start of a run, so an inner run is not
		// rescanned from each of its positions: without PCRE JIT that is quadratic on a long run.
		return $text === null ? null : preg_replace('/^\p{Z}+|(?<!\p{Z})\p{Z}+$/uD', '', $text);
	}

	private function refuse(string $code, string $messageCode, array $replace = []): Result
	{
		return (new Result())->addError(new Error(Loc::getMessage($messageCode, $replace), $code));
	}
}
