<?php

namespace Bitrix\Landing\Controller;

use Bitrix\Landing\Markup\Editor\AiTurnAnswer;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;

/**
 * Actions of the Retouch editor of a custom markup page.
 *
 * landing.markupeditor.getAnswerStatus (contract C1): the turn controller of the editor asks whether the
 * agent has answered the question of the turn. The checks and the reading are made by AiTurnAnswer.
 */
class MarkupEditor extends Controller
{
	protected function getDefaultPreFilters(): array
	{
		return [
			new ActionFilter\Authentication(),
			new ActionFilter\Csrf(),
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
		];
	}

	/**
	 * @param int $landingId The page of the turn.
	 * @param int $questionId The message the user sent to the chat of the site.
	 * @return array{status: string}|null The status of the answer; null with an error
	 *  `access-denied` or `unavailable` when it is not given.
	 */
	public function getAnswerStatusAction(int $landingId, int $questionId): ?array
	{
		$userId = (int)CurrentUser::get()->getId();
		$result = $this->createAnswer()->getStatus($userId, $landingId, $questionId);
		if (!$result->isSuccess())
		{
			$error = $result->getErrors()[0];
			$this->addError(new Error($error->getMessage(), $error->getCode()));

			return null;
		}

		return ['status' => (string)$result->getData()['status']];
	}

	protected function createAnswer(): AiTurnAnswer
	{
		return new AiTurnAnswer();
	}
}
