<?php

namespace Bitrix\Crm\Controller\Activity;

use Bitrix\Crm\Controller\Base;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Integration\AI\AIManager;
use Bitrix\Crm\Integration\AI\JobRepository;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;

class Call extends Base
{
	/**
	 * REST method: crm.activity.call.getTranscript
	 *
	 * Returns call transcription for the given activity.
	 *
	 * Scope: crm
	 * Parameter: activityId — ID of the call activity.
	 *
	 * Success:      transcription with optional segments and speakerSource
	 * No data yet:  result => null  (no error)
	 * Not found:    getNotFoundError
	 * No access:    getAccessDeniedError (AI disabled or no read permission)
	 *
	 * @param int $activityId
	 *
	 * @return array|null
	 */
	public function getTranscriptAction(int $activityId): ?array
	{
		if (!AIManager::isAiCallProcessingEnabled())
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		$bindings = \CCrmActivity::GetBindings($activityId);
		if (empty($bindings))
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		$hasAccess = false;
		$itemPermissions = Container::getInstance()->getUserPermissions()->item();
		foreach ($bindings as $binding)
		{
			if ($itemPermissions->canRead((int)$binding['OWNER_TYPE_ID'], (int)$binding['OWNER_ID']))
			{
				$hasAccess = true;
				break;
			}
		}

		if (!$hasAccess)
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		// The transcript of a call closed to the user (its client is hidden from him) is answered as of no call.
		$readerId = (int)Container::getInstance()->getContext()->getUserId();
		if (FormActivityConcealment::forHitReader($readerId)->closedContentIdsOf([$activityId]) !== [])
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		$result = JobRepository::getInstance()->getTranscribeCallRecordingResultByActivity($activityId);
		if (
			$result === null
			|| !$result->isSuccess()
			|| $result->isPending()
			|| $result->getPayload() === null
		)
		{
			return null;
		}

		$payload = $result->getPayload()->toArray();
		$response = ['transcription' => $payload['transcription']];
		foreach (['segments', 'speakerSource'] as $field)
		{
			if (isset($payload[$field]))
			{
				$response[$field] = $payload[$field];
			}
		}

		return $response;
	}
}
