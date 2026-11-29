<?php

namespace Bitrix\Vote\Controller\Integration;


use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Vote\Attachment\ImMessageConnector;
use Bitrix\Vote\Attachment\Manager;
use Bitrix\Vote\Config\Feature\PollsLifecycleFlag;
use Bitrix\Vote\Integration\Im\ImVote;
use Bitrix\Vote\Integration\Im\Result\ImVoteSendResult;
use Bitrix\Vote\Service\AttachedVoteFrontendFormatService;

class Im extends Controller
{
	public function sendAction(
		int $chatId,
		array $IM_MESSAGE_VOTE_DATA,
		?string $templateId = null,
	): ?array
	{
		$currentUserId = (int)CurrentUser::get()->getId();
		if ($currentUserId <= 0)
		{
			$this->addError(new Error('Access denied'));

			return null;
		}

		$result = ImVote::sendVote($chatId, $currentUserId, $IM_MESSAGE_VOTE_DATA, $templateId);
		if ($result instanceof ImVoteSendResult)
		{
			$response = [
				'messageId' => $result->messageId,
				'voteId' => $result->voteId,
			];
			if (Feature::isEnabled(PollsLifecycleFlag::class))
			{
				$response = $this->enrichResponse($response, $result, $currentUserId);
			}

			return $response;
		}

		$this->addErrors($result->getErrors());

		return null;
	}

	/**
	 * Returns the features of the chat poll integration the client may rely on.
	 *
	 * @return array
	 */
	public function getCapabilitiesAction(): array
	{
		return ['idempotentSend' => true];
	}

	protected function createFrontendFormatService(): AttachedVoteFrontendFormatService
	{
		return new AttachedVoteFrontendFormatService();
	}

	/**
	 * Adds the card state of the author; the poll is published already, so a failure only leaves the state out.
	 */
	private function enrichResponse(array $response, ImVoteSendResult $result, int $userId): array
	{
		try
		{
			$attach = Manager::loadFirstFromEntity('im', ImMessageConnector::className(), $result->messageId);
			if ($attach && (int)$attach->getVoteId() === $result->voteId && $attach->canRead($userId))
			{
				$card = $this->createFrontendFormatService()->format($attach, $userId);
				if (array_key_exists('isAuthor', $card))
				{
					$response['isAuthor'] = $card['isAuthor'];
					$response['canVote'] = $card['canVote'];
				}
			}
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}

		return $response;
	}
}
