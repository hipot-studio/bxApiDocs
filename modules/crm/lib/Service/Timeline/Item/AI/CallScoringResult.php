<?php

namespace Bitrix\Crm\Service\Timeline\Item\AI;

use Bitrix\Crm\Copilot\AiQualityAssessment\Controller\AiQualityAssessmentController;
use Bitrix\Crm\Copilot\AiQualityAssessment\Entity\AiQualityAssessmentTable;
use Bitrix\Crm\Integration\AI\AIManager;
use Bitrix\Crm\Integration\AI\JobRepository;
use Bitrix\Crm\Integration\AI\Result;
use Bitrix\Crm\Service\Timeline\Layout\Action;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock;
use Bitrix\Crm\Service\Timeline\Layout\Common;
use Bitrix\Crm\Service\Timeline\Layout\Footer\Button;
use Bitrix\Crm\Service\Timeline\Layout\Header\Tag;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Uri;

final class CallScoringResult extends Base
{
	protected function getAITypeId(): string
	{
		return 'CallScoringResult';
	}

	protected function getAdditionalIconCode(): string
	{
		return 'ai-scoring';
	}

	protected function getOpenButtonTitle(): string
	{
		return Loc::getMessage('CRM_TIMELINE_ACTIVITY_AI_CALL_SCORING_OPEN_BTN');
	}

	protected function getOpenAction(): ?Action
	{
		$communication = $this->getAssociatedEntityModel()?->get('COMMUNICATION') ?? [];
		$userData = $this->getResponsibleUser();
		$createdTimestamp = (new DateTime($this->getAssociatedEntityModel()?->get('CREATED')))->getTimestamp();

		return (new Action\JsEvent('CallScoringResult:Open'))
			->addActionParamInt('activityId', $this->getActivityId())
			->addActionParamInt('ownerTypeId', $this->getContext()->getEntityTypeId())
			->addActionParamInt('ownerId', $this->getContext()->getEntityId())
			->addActionParamString('clientDetailUrl', isset($communication['SHOW_URL']) ? new Uri($communication['SHOW_URL']) : null)
			->addActionParamString('clientFullName', $communication['TITLE'] ?? '')
			->addActionParamInt('activityCreated', $createdTimestamp)
			->addActionParamString('userPhotoUrl', $userData['PHOTO_URL'] ?? '')
			->addActionParamInt('jobId', $this->getJobId())
			->addActionParamInt('assessmentSettingsId', $this->getScoringResult()['ASSESSMENT_SETTING_ID'] ?? null)
			->addActionParamBoolean('isV2', AIManager::isCallScoringV2Enabled())
		;
	}

	protected function getJobResult(): ?Result
	{
		$activityId = $this->getActivityId();
		if ($activityId === null)
		{
			return null;
		}

		return JobRepository::getInstance()->getCallScoringResult($activityId, $this->getJobId());
	}

	protected function buildJobLanguageBlock(): ?ContentBlock
	{
		return null;
	}

	public function getIconCode(): ?string
	{
		return Common\Icon::AI_COPILOT;
	}

	public function getTitle(): ?string
	{
		return Loc::getMessage(
			'CRM_TIMELINE_ACTIVITY_AI_CALL_SCORING_RESULT_TITLE',
			['#COPILOT_NAME#' => AIManager::getCopilotName()]
		);
	}

	public function getContentBlocks(): ?array
	{
		if ($this->isClosedCall())
		{
			return parent::getContentBlocks();
		}

		$result = [];

		$block = $this->buildCallScoringBlock();
		if (isset($block))
		{
			$result['callScoring'] = $block;
		}

		return $result;
	}

	public function getButtons(): ?array
	{
		$buttons = parent::getButtons();
		if ($this->isClosedCall())
		{
			return $buttons;
		}

		$scoringResult = $this->getScoringResult();
		if (isset($scoringResult['ASSESSMENT_SETTING_ID']))
		{
			$buttons['editPromptButton'] =
				(new Button(Loc::getMessage('CRM_TIMELINE_ACTIVITY_AI_CALL_SCORING_OPEN_SETTINGS_BTN'), Button::TYPE_SECONDARY))
					->setAction(
						(new Action\JsEvent('CallScoringResult:EditPrompt'))
							->addActionParamInt('assessmentSettingId', $scoringResult['ASSESSMENT_SETTING_ID'])
							->setAnimation(Action\Animation::disableBlock())
					)
					->setScopeWeb()
			;
		}

		return $buttons;
	}

	public function getTags(): ?array
	{
		$scoringResult = $this->isClosedCall() ? null : $this->getScoringResult();
		if (!$scoringResult)
		{
			return null;
		}

		$tags = [];

		$numberOfScore = AiQualityAssessmentController::getInstance()->getCountByFilter([
			'=ACTIVITY_ID' => $this->getActivityId(),
			'=ACTIVITY_TYPE' => AiQualityAssessmentTable::ACTIVITY_TYPE_CALL,
			'=RATED_USER_ID' => $this->getAssociatedEntityModel()?->get('RESPONSIBLE_ID'),
		]);

		if ($scoringResult['USE_IN_RATING'] === 'Y' && $numberOfScore > 1)
		{
			$tags['use_in_rating'] = new Tag(
				Loc::getMessage('CRM_TIMELINE_ACTIVITY_AI_CALL_SCORING_TAG_USE_IN_RATING'),
				Tag::TYPE_PRIMARY
			);
		}

		if ((int)($scoringResult['ASSESSMENT'] ?? 0) < (int)($scoringResult['LOW_BORDER'] ?? 0))
		{
			$tags['failed'] = new Tag(
				Loc::getMessage('CRM_TIMELINE_ACTIVITY_AI_CALL_SCORING_TAG_FAILED'),
			Tag::TYPE_FAILURE
			);
		}

		return $tags;
	}

	private function buildCallScoringBlock(): ?ContentBlock
	{
		$result = $this->getScoringResult();
		if ($result)
		{
			$userData = $this->getResponsibleUser();

			return (new ContentBlock\Copilot\CallScoring())
				->setUserName($userData['FORMATTED_NAME'] ?? '')
				->setUserAvatarUrl($userData['PHOTO_URL'] ?? '')
				->setScoringData($result)
				->setAction($this->getOpenAction())
			;
		}

		return null;
	}

	private function getResponsibleUser(): array
	{
		return $this->getUserData($this->getAssociatedEntityModel()?->get('RESPONSIBLE_ID'));
	}

	private function getScoringResult(): ?array
	{
		$activityId = $this->getActivityId();
		if ($activityId === null)
		{
			return null;
		}

		return AiQualityAssessmentController::getInstance()
			->getByActivityIdAndJobId($activityId, $this->getJobId())
		;
	}
}
