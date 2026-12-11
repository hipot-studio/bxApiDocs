<?php

namespace Bitrix\Crm\Service\Timeline\Item\AI;

use Bitrix\Crm\Activity\Provider\OpenLine;
use Bitrix\Crm\Integration\AI\AIManager;
use Bitrix\Crm\Integration\AI\Operation\SummarizeCallTranscription;
use Bitrix\Crm\Integration\AI\Result;
use Bitrix\Crm\Service\Timeline\Item\Configurable;
use Bitrix\Crm\Service\Timeline\Layout\Action;
use Bitrix\Crm\Service\Timeline\Layout\Action\JsEvent;
use Bitrix\Crm\Service\Timeline\Layout\Action\Redirect;
use Bitrix\Crm\Service\Timeline\Layout\Body;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\Client;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\ContentBlockFactory;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\ContentBlockWithTitle;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\Text;
use Bitrix\Crm\Service\Timeline\Layout\Common;
use Bitrix\Crm\Service\Timeline\Layout\Footer\Button;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Uri;

abstract class Base extends Configurable
{
	public const SUPPORTED_ACTIVITY_PROVIDER = SummarizeCallTranscription::SUPPORTED_ACTIVITY_PROVIDER_IDS;

	private const HELPDESK_ABOUT_JOB_LANG = '20423978';

	private ?bool $isClosedCall = null;

	abstract protected function getAITypeId(): string;
	abstract protected function getOpenAction(): ?Action;
	abstract protected function getAdditionalIconCode(): string;
	abstract protected function getOpenButtonTitle(): string;
	abstract protected function getJobResult(): ?Result;

	final public function getType(): string
	{
		return sprintf('AI:%s', $this->getAITypeId());
	}

	public function getIconCode(): ?string
	{
		return Common\Icon::AI_PROCESS;
	}

	final public function getLogo(): ?Body\Logo
	{
		return Common\Logo::getInstance(Common\Logo::AI_COPILOT)
			->createLogo()
			?->setInCircle(false)
			?->setAdditionalIconType(Body\Logo::ICON_TYPE_PURPLE)
			?->setAdditionalIconCode($this->getAdditionalIconCode())
		;
	}

	public function getContentBlocks(): ?array
	{
		$result = [];

		$clientBlock = $this->buildClientBlock(Client::BLOCK_WITH_FIXED_TITLE);
		if (isset($clientBlock))
		{
			$result['client'] = $clientBlock;
		}

		$responsibleUserBlock = $this->buildResponsibleUserBlock();
		if (isset($responsibleUserBlock))
		{
			$result['responsibleUser'] = $responsibleUserBlock;
		}

		$baseActivityBlock = $this->buildBaseActivityBlock();
		if (isset($baseActivityBlock))
		{
			$result['baseActivity'] = $baseActivityBlock;
		}

		if ($this->isClosedCall())
		{
			$result['closedCall'] = $this->buildClosedCallBlock();

			return $result;
		}

		$jobLanguageBlock = $this->buildJobLanguageBlock();
		if (isset($jobLanguageBlock))
		{
			$result['jobLanguage'] = $jobLanguageBlock;
		}

		return $result;
	}

	public function getButtons(): ?array
	{
		if ($this->isClosedCall())
		{
			return [];
		}

		$openButton = (new Button($this->getOpenButtonTitle(), Button::TYPE_SECONDARY))
			->setScopeWeb()
			->setAction($this->getOpenAction())
		;

		return [
			'openButton' => $openButton
		];
	}

	final public function needShowNotes(): bool
	{
		return true;
	}

	final protected function getActivityId(): ?int
	{
		return $this->getModel()->getAssociatedEntityId();
	}

	final protected function getJobId(): ?int
	{
		return $this->getModel()->getSettings()['JOB_ID'] ?? null;
	}

	/**
	 * Whether the result is one of a call closed to the reader: a client (a contact, a company) is closed to him in a
	 * record the entry is bound to. What the call said - its transcript, its summary, its scoring, the fields filled
	 * from it - is none of his ({@see \Bitrix\Crm\Service\Timeline\Item\Activity\Call}); the entry stays.
	 */
	final protected function isClosedCall(): bool
	{
		$this->isClosedCall ??= FormActivityConcealment::isCall([
			'TYPE_ID' => $this->getAssociatedEntityModel()?->get('TYPE_ID'),
			'PROVIDER_ID' => $this->getAssociatedEntityModel()?->get('PROVIDER_ID'),
		])
			&& (
				$this->isClientHidden(\CCrmOwnerType::Contact)
				|| $this->isClientHidden(\CCrmOwnerType::Company)
			)
		;

		return $this->isClosedCall;
	}

	private function buildClosedCallBlock(): ContentBlock
	{
		return (new Text())
			->setValue(Loc::getMessage('CRM_TIMELINE_AI_CALL_CLOSED'))
			->setColor(Text::COLOR_BASE_70)
			->setFontSize(Text::FONT_SIZE_SM)
		;
	}

	final protected function getActivityProvider(): ?string
	{
		$providerId = $this->getAssociatedEntityModel()?->get('PROVIDER_ID');
		if (in_array($providerId, self::SUPPORTED_ACTIVITY_PROVIDER, true))
		{
			return $providerId;
		}

		return null;
	}

	private function buildResponsibleUserBlock(): ?ContentBlock
	{
		$data = $this->getUserData($this->getAssociatedEntityModel()?->get('RESPONSIBLE_ID'));
		if (empty($data))
		{
			return null;
		}

		$url = isset($data['SHOW_URL']) ? new Uri($data['SHOW_URL']) : null;
		$textOrLink = ContentBlockFactory::createTextOrLink($data['FORMATTED_NAME'], $url ? new Redirect($url) : null);

		return (new ContentBlockWithTitle())
			->setTitle(Loc::getMessage('CRM_TYPE_ITEM_FIELD_ASSIGNED_BY_ID'))
			->setContentBlock($textOrLink->setIsBold(true))
			->setInline()
		;
	}

	/**
	 * @param string $creator Unused; kept for LSP compatibility with Configurable::buildBaseActivityBlock().
	 *
	 * @return ContentBlock|null
	 */
	protected function buildBaseActivityBlock(string $creator = ''): ?ContentBlock
	{
		$subject = $this->getModel()->getAssociatedEntityModel()?->get('SUBJECT');

		$providerId = $this->getActivityProvider();
		if ($this->isClosedCall())
		{
			$model = $this->getModel()->getAssociatedEntityModel();
			$subject = LegacyHistoryGuard::kindOfActivity([
				'TYPE_ID' => $model?->get('TYPE_ID'),
				'PROVIDER_ID' => $model?->get('PROVIDER_ID'),
				'PROVIDER_TYPE_ID' => $model?->get('PROVIDER_TYPE_ID'),
				'DIRECTION' => $model?->get('DIRECTION'),
			]);
		}
		elseif ($providerId === OpenLine::getId())
		{
			$userCode = $this->getModel()->getAssociatedEntityModel()?->get('PROVIDER_PARAMS')['USER_CODE'];
			$subject = OpenLine::getChatName($userCode);
		}

		if (empty($subject))
		{
			return null;
		}

		return (new ContentBlockWithTitle())
			->setTitle(Loc::getMessage('CRM_TIMELINE_TITLE_ACTIVITY_AI_CALL_BASE_TITLE'))
			->setContentBlock(
				(new Text())
					->setValue($subject)
					->setColor(Text::COLOR_BASE_70)
					->setFontWeight(Text::FONT_WEIGHT_MEDIUM)
			)
			->setInline()
		;
	}

	protected function buildJobLanguageBlock(): ?ContentBlock
	{
		$languageTitle = $this->getJobResultLanguageTitle();
		if ($languageTitle === null)
		{
			return null;
		}

		$moreDetailLink = (new ContentBlock\Link())
			->setValue(Loc::getMessage('CRM_TIMELINE_ACTIVITY_AI_FILLING_JOB_LANGUAGE_TEXT_DETAILS_LINK_TITLE'))
			->setAction((new JsEvent('Helpdesk:Open'))
				->addActionParamString('articleCode', self::HELPDESK_ABOUT_JOB_LANG)
			)
			->setDecoration(Text::DECORATION_UNDERLINE)
		;

		$replacement = [
			'#COPILOT_NAME#' => (new Text())->setValue(AIManager::getCopilotName()),
			'#LANGUAGE_TITLE#' => (new Text())->setValue(mb_strtolower($languageTitle)),
			'#DETAILS_LINK#' => $moreDetailLink,
		];

		return ContentBlock\ContentBlockFactory::createLineOfTextFromTemplate(
			Loc::getMessage('CRM_TIMELINE_ACTIVITY_AI_FILLING_JOB_LANGUAGE_TEXT'),
			$replacement,
			'jobLanguage',
		)->setTextColor(Text::COLOR_BASE_60);
	}

	protected function getJobResultLanguageTitle(): ?string
	{
		$jobResult = $this->getJobResult();
		if ($jobResult === null)
		{
			return null;
		}

		$languageId = $jobResult->getLanguageId() ?? Application::getInstance()->getContext()->getLanguage();

		return AIManager::getAvailableLanguageList()[$languageId] ?? null;
	}
}
