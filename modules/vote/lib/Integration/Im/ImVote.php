<?php

namespace Bitrix\Vote\Integration\Im;

use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Main;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\Diag\ExceptionHandlerLog;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vote\AnswerTypes;
use Bitrix\Vote\Attachment\UfCompatibleChannelCreator;
use Bitrix\Vote\Config\Feature;
use Bitrix\Vote\Config\Feature\PollsLifecycleFlag;
use Bitrix\Vote\Integration\Im\Result\ImVoteSendResult;
use Bitrix\Vote\Vote;
use Bitrix\Vote\Vote\Anonymity;
use Bitrix\Vote\Vote\EventLimits;
use Bitrix\Vote\Vote\Option;
use Bitrix\Vote\VoteTable;

class ImVote
{
	public const MESSAGE_COMPONENT_ID = 'VoteMessage';
	public const MESSAGE_COMPONENT_PARAM_VOTE_ID = 'id';
	public const OPEN_DATE_END_INTERVAL = '10Y';
	public const ERROR_DATA_INVALID = 'VOTE_DATA_INVALID';
	public const ERROR_IM_NOT_AVAILABLE = 'VOTE_IM_NOT_AVAILABLE';
	public const ERROR_MESSAGE_DENIED = 'VOTE_MESSAGE_DENIED';
	public const ERROR_SEND_TEMPLATE_CONFLICT = 'VOTE_SEND_TEMPLATE_CONFLICT';
	public const ERROR_SEND_IN_PROGRESS = 'VOTE_SEND_IN_PROGRESS';
	public const ERROR_SAVE_FAILED = 'VOTE_SAVE_FAILED';
	public const ERROR_CHANNEL_FAILED = 'VOTE_CHANNEL_FAILED';
	public const ERROR_MESSAGE_FAILED = 'VOTE_MESSAGE_FAILED';
	private const OWN_ANSWER_PARAM = 'ALLOW_OWN_ANSWER';
	private const DEADLINE_PARAM = 'DEADLINE';
	private const DEADLINE_TOLERANCE_SECONDS = 5 * 60;
	private const MESSAGE_DENIAL_CODES = [
		'ERROR_NO_ACCESS',
		'CANCELED',
		'CHAT_ID',
		'ACCESS_DENIED',
		'TEXT_FIELD_DISABLED',
	];

	public static function isAvailable(): bool
	{
		return Feature::instance()->isImIntegrationEnabled() && Loader::includeModule('im');
	}

	public static function getMinAnswersCount(): int
	{
		return 2;
	}

	public static function getMaxQuestionsCount(): int
	{
		return 1;
	}

	public static function getMaxAnswersCount(): int
	{
		return 10;
	}

	public static function sendVote(
		int $chatId,
		int $ownerUserId,
		array $voteFields,
		?string $templateId = null,
	): ImVoteSendResult|Result
	{
		if (!static::isAvailable())
		{
			return self::refuse(Loc::getMessage('VOTE_INTEGRATION_IM_NOT_AVAILABLE'), self::ERROR_IM_NOT_AVAILABLE);
		}

		$claim = ImVoteTemplateClaim::claim($templateId);
		if ($claim->isPublished())
		{
			return self::replay((int)$claim->getMessageId(), $chatId, $ownerUserId);
		}

		if ($claim->isBusy())
		{
			return self::refuse(Loc::getMessage('VOTE_INTEGRATION_IM_SEND_IN_PROGRESS'), self::ERROR_SEND_IN_PROGRESS);
		}

		$publication = new ImVotePublication($claim, $ownerUserId);
		$messageId = 0;
		try
		{
			$channelId = static::getOrCreateImMessageChannel();
			if ($channelId <= 0)
			{
				return self::refuse(Loc::getMessage('VOTE_INTEGRATION_IM_CHANNEL_FAILED'), self::ERROR_CHANNEL_FAILED);
			}

			$now = new DateTime();
			$allowOwnAnswer = self::extractOwnAnswerParam($voteFields);
			$deadlineResult = self::extractDeadlineParam($voteFields, $now);
			if (!$deadlineResult->isSuccess())
			{
				return $deadlineResult;
			}

			$deadline = $deadlineResult->getData()['deadline'];
			$voteFields = self::prepareVoteData(
				$channelId,
				$voteFields,
				$ownerUserId,
				$allowOwnAnswer,
				$now,
				$deadline,
			);
			$validateResult = self::validateVoteData($voteFields); // check modified $voteFields
			if (!$validateResult->isSuccess())
			{
				return $validateResult;
			}

			if ($allowOwnAnswer)
			{
				$voteFields = self::addOwnAnswer($voteFields);
			}

			try
			{
				$voteId = self::saveVoteData($voteFields);
			}
			catch (ArgumentException $exception)
			{
				return self::refuse($exception->getMessage(), self::ERROR_DATA_INVALID);
			}

			if ($voteId <= 0)
			{
				return self::refuse(Loc::getMessage('VOTE_INTEGRATION_IM_SAVE_ERROR'), self::ERROR_SAVE_FAILED);
			}
			$publication->setVote($voteId, $deadline);

			$savedVoteData = Vote::getData($voteId);
			if (empty($savedVoteData))
			{
				return self::refuse(Loc::getMessage('VOTE_INTEGRATION_IM_SAVE_ERROR'), self::ERROR_SAVE_FAILED);
			}

			$messageId = self::addMessage(
				[
					'MESSAGE_TYPE' => IM_MESSAGE_CHAT,
					'TO_CHAT_ID' => $chatId,
					'FROM_USER_ID' => $ownerUserId,
					'MESSAGE' => self::getFallbackText($savedVoteData),
					'TEMPLATE_ID' => $templateId,
					'PARAMS' => [
						'COMPONENT_ID' => self::MESSAGE_COMPONENT_ID,
						'COMPONENT_PARAMS' => [
							self::MESSAGE_COMPONENT_PARAM_VOTE_ID => $voteId,
							'data' => self::formatVoteData($savedVoteData),
						],
					],
				] + $claim->getSendFields(),
				$publication,
			);
			if ($messageId <= 0)
			{
				return self::getMessageRefusal();
			}

			return new ImVoteSendResult($messageId, $voteId);
		}
		finally
		{
			if ($messageId > 0)
			{
				$publication->finish($messageId);
			}
			else
			{
				$publication->compensate();
			}
		}
	}

	public static function getOrCreateImMessageChannel(): int
	{
		return UfCompatibleChannelCreator::getOrCreateChannel('IM_MESSAGE_CHANNEL');
	}

	/**
	 * Returns the poll published under the templateId when it is the same publication of the user.
	 */
	private static function replay(int $messageId, int $chatId, int $ownerUserId): ImVoteSendResult|Result
	{
		$message = new Message($messageId);
		$voteId = self::findReplayVoteId($message, $chatId, $ownerUserId);
		if ($voteId === null)
		{
			return self::refuse(
				Loc::getMessage('VOTE_INTEGRATION_IM_TEMPLATE_CONFLICT'),
				self::ERROR_SEND_TEMPLATE_CONFLICT,
			);
		}

		return new ImVoteSendResult($messageId, $voteId);
	}

	private static function findReplayVoteId(Message $message, int $chatId, int $ownerUserId): ?int
	{
		if (
			(int)$message->getId() <= 0
			|| $message->getChatId() !== $chatId
			|| $message->getAuthorId() !== $ownerUserId
		)
		{
			return null;
		}

		$params = $message->getParams();
		$componentParams = $params->get(Params::COMPONENT_PARAMS)->getValue();
		$voteId = is_array($componentParams) ? (int)($componentParams[self::MESSAGE_COMPONENT_PARAM_VOTE_ID] ?? 0) : 0;
		if ($params->get(Params::COMPONENT_ID)->getValue() !== self::MESSAGE_COMPONENT_ID || $voteId <= 0)
		{
			return null;
		}

		$vote = VoteTable::query()
			->setSelect(['AUTHOR_ID'])
			->where('ID', $voteId)
			->fetch()
		;
		if (!$vote || (int)$vote['AUTHOR_ID'] !== $ownerUserId)
		{
			return null;
		}

		return $message->getChat()->checkAccess($ownerUserId)->isSuccess() ? $voteId : null;
	}

	/**
	 * Saves the poll in a transaction, so a failure after the poll row is written leaves no poll behind.
	 *
	 * @throws ArgumentException
	 */
	private static function saveVoteData(array $voteFields): int
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$voteId = (int)Vote::saveData(0, $voteFields);
		}
		catch (\Throwable $exception)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (TransactionException)
			{
				// MySQL has already rolled back the savepoint before reporting a nested rollback.
			}

			throw $exception;
		}
		// a failed commit has already lowered the transaction level, so it is not followed by a rollback
		$connection->commitTransaction();

		return $voteId;
	}

	/**
	 * Sends the poll message; when CIMMessenger::Add throws, the message it may have saved is looked for.
	 */
	private static function addMessage(array $fields, ImVotePublication $publication): int
	{
		global $APPLICATION;

		$APPLICATION->ResetException();
		try
		{
			return (int)\CIMMessenger::Add($fields);
		}
		catch (\Throwable $exception)
		{
			$messageId = (int)$publication->resolveMessageId();
			if ($messageId <= 0)
			{
				$publication->keepUnresolved($exception);

				throw $exception;
			}

			Application::getInstance()->getExceptionHandler()->writeToLog(
				$exception,
				ExceptionHandlerLog::CAUGHT_EXCEPTION,
			);

			return $messageId;
		}
	}

	private static function getMessageRefusal(): Result
	{
		global $APPLICATION;

		$exception = $APPLICATION->GetException();
		$code = $exception ? $exception->GetID() : null;
		$isDenied = in_array($code, self::MESSAGE_DENIAL_CODES, true);

		return self::refuse(
			Loc::getMessage('VOTE_INTEGRATION_IM_MESSAGE_FAILED'),
			$isDenied ? self::ERROR_MESSAGE_DENIED : self::ERROR_MESSAGE_FAILED,
		);
	}

	private static function refuse(?string $message, string $code): Result
	{
		return (new Result())->addError(new Error((string)$message, $code));
	}

	private static function getFallbackText(array $voteFields): ?string
	{
		if (isset($voteFields['QUESTIONS']) && is_array($voteFields['QUESTIONS']))
		{
			$firstKey = array_key_first($voteFields['QUESTIONS']);

			return trim($voteFields['QUESTIONS'][$firstKey]['QUESTION'] ?? '');
		}

		return null;
	}

	/**
	 * Takes the own answer parameter out of the poll fields, which the vote entity does not know.
	 */
	private static function extractOwnAnswerParam(array &$voteFields): bool
	{
		$isRequested = ($voteFields[self::OWN_ANSWER_PARAM] ?? null) === 'Y';
		unset($voteFields[self::OWN_ANSWER_PARAM]);

		return $isRequested && Main\Config\Feature::isEnabled(PollsLifecycleFlag::class);
	}

	/**
	 * Takes the deadline parameter out of the poll fields: the RFC 3339 moment is checked here, the field keeps a date.
	 * A deadline a little in the past is the delay between the click and the publication, so it becomes $now.
	 */
	private static function extractDeadlineParam(array &$voteFields, DateTime $now): Result
	{
		$value = $voteFields[self::DEADLINE_PARAM] ?? null;
		unset($voteFields[self::DEADLINE_PARAM]);

		$result = (new Result())->setData(['deadline' => null]);
		if (!Main\Config\Feature::isEnabled(PollsLifecycleFlag::class) || $value === null || $value === '')
		{
			return $result;
		}

		$deadline = null;
		if (is_string($value) && preg_match('/(?:[Zz]|[+-][0-9]{2}:[0-9]{2})\z/', $value) === 1)
		{
			// DateTime keeps only a numeric offset of the value, the UTC designator would be read in the server zone
			$value = preg_replace('/[Zz]\z/', '+00:00', $value);
			$deadline = DateTime::tryParse($value, \DateTimeInterface::RFC3339);
		}
		$nowTimestamp = $now->getTimestamp();
		if (
			$deadline === null
			|| $deadline->getTimestamp() < $nowTimestamp - self::DEADLINE_TOLERANCE_SECONDS
			|| $deadline->getTimestamp() > (clone $now)->add('1Y')->getTimestamp()
		)
		{
			return $result->addError(
				new Error(Loc::getMessage('VOTE_INTEGRATION_IM_DEADLINE_INVALID'), 'DEADLINE_INVALID')
			);
		}

		return $result->setData(['deadline' => $deadline->getTimestamp() < $nowTimestamp ? clone $now : $deadline]);
	}

	private static function prepareVoteData(
		int $channelId,
		array $voteFields,
		int $ownerId,
		bool $allowOwnAnswer,
		DateTime $now,
		?DateTime $deadline,
	): array
	{
		// the client sets only what the creation form asks for, the other poll fields belong to the server
		$voteFields = [
			'QUESTIONS' => $voteFields['QUESTIONS'] ?? null,
			'ANONYMITY' => self::prepareAnonymity($voteFields['ANONYMITY'] ?? null),
			'OPTIONS' => $voteFields['OPTIONS'] ?? 0,
		];
		$voteFields['CHANNEL_ID'] = $channelId;
		$voteFields['DATE_START'] = $now;
		$voteFields['DATE_END'] = $deadline ?? (clone $now)->add(self::OPEN_DATE_END_INTERVAL);
		$voteFields['DEADLINE'] = $deadline;
		$voteFields['DEADLINE_STOPPED_AT'] = null;
		$voteFields['STOP_EVENT_HANDLED'] = 0;
		$voteFields['UNIQUE_TYPE'] = EventLimits::BY_USER_ID | EventLimits::BY_USER_AUTH;
		$voteFields['AUTHOR_ID'] = $ownerId;
		// the mobile app sends OPTIONS as an array
		$options = (int)($voteFields['OPTIONS'] ?? 0) & ~Option::ALLOW_OWN_ANSWER;
		$voteFields['OPTIONS'] = $allowOwnAnswer ? $options | Option::ALLOW_OWN_ANSWER : $options;

		return $voteFields;
	}

	private static function prepareAnonymity(mixed $value): int
	{
		$anonymity = is_scalar($value) ? (int)$value : Anonymity::PUBLICLY;

		return $anonymity === Anonymity::ANONYMOUSLY ? Anonymity::ANONYMOUSLY : Anonymity::PUBLICLY;
	}

	/**
	 * Makes the answers of the client ordinary and appends the own answer as the last row of the question.
	 */
	private static function addOwnAnswer(array $voteFields): array
	{
		foreach ($voteFields['QUESTIONS'] as &$question)
		{
			foreach ($question['ANSWERS'] as &$answer)
			{
				$fieldType = (int)($answer['FIELD_TYPE'] ?? AnswerTypes::RADIO);
				if ($fieldType === AnswerTypes::TEXT || $fieldType === AnswerTypes::TEXTAREA)
				{
					$answer['FIELD_TYPE'] = AnswerTypes::RADIO;
				}
			}
			unset($answer);
		}
		unset($question);

		// Vote::checkData drops an answer without a text; ru is the source language and always has the phrase
		$label =
			Loc::getMessage('VOTE_INTEGRATION_IM_OWN_ANSWER_LABEL')
			?: Loc::getMessage('VOTE_INTEGRATION_IM_OWN_ANSWER_LABEL', null, 'ru')
		;

		$lastQuestionKey = array_key_last($voteFields['QUESTIONS']);
		$voteFields['QUESTIONS'][$lastQuestionKey]['ANSWERS'][] = [
			'MESSAGE' => $label,
			'MESSAGE_TYPE' => 'text',
			'FIELD_TYPE' => AnswerTypes::TEXT,
		];

		return $voteFields;
	}

	private static function validateVoteData(array &$voteFields): Result
	{
		$formatResult = self::validateQuestionsFormat($voteFields);
		if (!$formatResult->isSuccess())
		{
			return $formatResult;
		}

		try
		{
			$check = Vote::checkData($voteFields);
		}
		catch (ArgumentException $exception)
		{
			return self::refuse($exception->getMessage(), self::ERROR_DATA_INVALID);
		}

		if (empty($voteFields['QUESTIONS']) || !is_array($voteFields['QUESTIONS']))
		{
			return self::refuse(Loc::getMessage('VOTE_INTEGRATION_IM_QUESTIONS_EMPTY'), self::ERROR_DATA_INVALID);
		}

		if (!$check)
		{
			return self::refuse(Loc::getMessage('VOTE_INTEGRATION_IM_NOT_VALID'), self::ERROR_DATA_INVALID);
		}

		if (count($voteFields['QUESTIONS']) > self::getMaxQuestionsCount())
		{
			return self::refuse(
				Loc::getMessage('VOTE_INTEGRATION_IM_TO_MANY_QUESTIONS', [
					'#COUNT#' => self::getMaxQuestionsCount(),
				]),
				self::ERROR_DATA_INVALID,
			);
		}

		foreach ($voteFields['QUESTIONS'] as $question)
		{
			if (
				!is_array($question)
				|| empty($question['ANSWERS'])
				|| count($question['ANSWERS']) < self::getMinAnswersCount()
			)
			{
				return self::refuse(
					Loc::getMessage('VOTE_INTEGRATION_IM_MIN_ANSWERS', [
						'#MIN_ANSWERS_COUNT#' => self::getMinAnswersCount(),
					]),
					self::ERROR_DATA_INVALID,
				);
			}

			if (
				!empty($question['ANSWERS'])
				&& is_array($question['ANSWERS'])
				&& count($question['ANSWERS']) > self::getMaxAnswersCount()
			)
			{
				return self::refuse(
					Loc::getMessage('VOTE_INTEGRATION_IM_TO_MANY_ANSWERS', [
						'#COUNT#' => self::getMaxAnswersCount(),
					]),
					self::ERROR_DATA_INVALID,
				);
			}
		}

		return new Result();
	}

	private static function validateQuestionsFormat(array $voteFields): Result
	{
		$questions = $voteFields['QUESTIONS'] ?? [];
		if (!is_array($questions))
		{
			return self::refuse(Loc::getMessage('VOTE_INTEGRATION_IM_NOT_VALID'), self::ERROR_DATA_INVALID);
		}

		if (empty($questions))
		{
			return self::refuse(Loc::getMessage('VOTE_INTEGRATION_IM_QUESTIONS_EMPTY'), self::ERROR_DATA_INVALID);
		}

		foreach ($questions as $question)
		{
			if (!is_array($question))
			{
				return self::refuse(Loc::getMessage('VOTE_INTEGRATION_IM_NOT_VALID'), self::ERROR_DATA_INVALID);
			}
		}

		return new Result();
	}

	private static function formatVoteData(array $fields): array
	{
		$options = (int)$fields['OPTIONS'];
		$hasOwnAnswer = Vote::findOwnAnswerId($options, $fields['QUESTIONS']) !== null;

		$data = [
			'ANONYMITY' => (int)$fields['ANONYMITY'],
			'OPTIONS' => $options & ~Option::ALLOW_OWN_ANSWER,
			'QUESTIONS' => array_map(
				fn(array $question) => self::formatVoteQuestion($question, $hasOwnAnswer),
				$fields['QUESTIONS'],
			),
		];
		if ($hasOwnAnswer)
		{
			$data['allowOwnAnswer'] = true;
		}

		return $data;
	}

	private static function formatVoteQuestion(array $question, bool $hasOwnAnswer): array
	{
		return [
			'ID' => (int)$question['ID'],
			'QUESTION' => $question['QUESTION'],
			'FIELD_TYPE' => (int)$question['FIELD_TYPE'],
			'ANSWERS' => array_map(
				fn(array $answer) => self::formatVoteAnswer($answer, $hasOwnAnswer),
				$question['ANSWERS'],
			),
		];
	}

	private static function formatVoteAnswer(array $answer, bool $hasOwnAnswer): array
	{
		$data = [
			'ID' => (int)$answer['ID'],
			'MESSAGE' => $answer['MESSAGE'],
			'REACTION' => $answer['REACTION'] ?? null,
		];
		if ($hasOwnAnswer)
		{
			$data['FIELD_TYPE'] = (int)$answer['FIELD_TYPE'];
		}

		return $data;
	}
}
