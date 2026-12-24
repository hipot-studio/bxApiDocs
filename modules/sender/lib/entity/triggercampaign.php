<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage sender
 * @copyright 2001-2012 Bitrix
 */
namespace Bitrix\Sender\Entity;

use Bitrix\Fileman\Block\Content\SliceConverter;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Sender\Internals\Model\MessageFieldTable;
use Bitrix\Sender\Internals\Model\MessageUtmTable;
use Bitrix\Sender\MailingChainTable;
use Bitrix\Sender\MailingTable;
use Bitrix\Sender\MailingTriggerTable;
use Bitrix\Sender\Runtime\Job;
use Bitrix\Sender\Security\User;
use Bitrix\Sender\TemplateTable;
use Bitrix\Sender\Templates\Type;
use Bitrix\Sender\Trigger;

Loc::loadMessages(__FILE__);

/**
 * Class Trigger
 * @package Bitrix\Sender\Entity
 */
class TriggerCampaign extends Campaign
{
	/** @var  Chain $chain */
	protected $chain;
	private static array $initializingPresets = [];

	/** @internal */
	public static function isInitializingPreset(int $campaignId): bool
	{
		return isset(self::$initializingPresets[$campaignId]);
	}

	public static function createFromPreset(array $preset): Result
	{
		$triggerFields = [
			'START' => Trigger\Settings::getArrayFromTrigger(
				Trigger\Manager::getOnce($preset['TRIGGER']['START']['ENDPOINT'])
			),
			'END' => Trigger\Settings::getArrayFromTrigger(
				Trigger\Manager::getOnce($preset['TRIGGER']['END']['ENDPOINT'])
			),
		];

		$campaign = (new self())
			->set('NAME', $preset['NAME'])
			->set('DESCRIPTION', $preset['DESC_USER'])
			->set('SITE_ID', SITE_ID)
			->set('TRIGGER_FIELDS', $triggerFields)
		;

		$result = new Result();
		$connection = Application::getConnection();
		$connection->startTransaction();
		$saved = false;
		$campaignId = 0;
		$letterIds = [];
		$messageIds = [];
		$userTemplateIds = [];
		try
		{
			$campaign->save();
			$campaignId = (int)$campaign->getId();
			if ($campaign->hasErrors())
			{
				return $result->addErrors($campaign->getErrors());
			}
			self::$initializingPresets[$campaignId] = true;

			Loader::requireModule('fileman');
			$slice = SliceConverter::SLICE_SECTION_ID . '/STYLES/page/';
			$defaultMessage = "<!--START $slice--><!--END $slice-->";
			$emailFromList = MailingChainTable::getDefaultEmailFromList();
			$userId = User::current()->getId();
			$parentId = null;

			foreach ($preset['CHAIN'] as $letterData)
			{
				$letter = (new Letter())
					->set('IS_TRIGGER', 'Y')
					->set('CREATED_BY', $userId)
					->set('UPDATED_BY', $userId)
					->set('CAMPAIGN_ID', $campaign->getId())
					->set('PARENT_ID', $parentId)
					->set('TITLE', trim(str_replace('#SITE_NAME#:', '', $letterData['SUBJECT'])))
					->set('TIME_SHIFT', $letterData['TIME_SHIFT'])
					->set('TEMPLATE_ID', $letterData['TEMPLATE_ID'])
					->set('TEMPLATE_TYPE', $letterData['TEMPLATE_TYPE'])
				;
				$message = $letter->getMessage();
				$config = $message->getConfiguration();
				$config->set('SUBJECT', $letterData['SUBJECT']);
				$config->set('MESSAGE', $defaultMessage);
				$config->set('EMAIL_FROM', current($emailFromList));
				$config->set('TEMPLATE_ID', $letterData['TEMPLATE_ID']);
				$config->set('TEMPLATE_TYPE', $letterData['TEMPLATE_TYPE']);
				try
				{
					$messageResult = $message->saveTriggerPresetConfiguration($config);
				}
				finally
				{
					if ($config->getId())
					{
						$messageIds[] = (int)$config->getId();
					}
				}
				if (!$messageResult->isSuccess())
				{
					return $messageResult;
				}

				$letter->set('MESSAGE_ID', $config->getId())->save();
				$parentId = $letter->getId();
				if ($parentId)
				{
					$letterIds[] = (int)$parentId;
				}
				if ($letter->hasErrors())
				{
					return $result->addErrors($letter->getErrors());
				}
				if (
					$letterData['TEMPLATE_TYPE'] === Type::getCode(Type::USER)
					&& !empty($letterData['TEMPLATE_ID'])
				)
				{
					$userTemplateIds[] = (int)$letterData['TEMPLATE_ID'];
				}
			}

			$triggerResult = MailingTable::updateChainTrigger($campaignId, initializePreset: true);
			if ($triggerResult !== null && !$triggerResult->isSuccess())
			{
				return $result->addErrors($triggerResult->getErrors());
			}

			$connection->commitTransaction();
			$saved = true;
			$campaignState = MailingTable::getRow([
				'select' => ['ACTIVE'],
				'filter' => ['=ID' => $campaignId],
			]);
			if (($campaignState['ACTIVE'] ?? null) === 'Y')
			{
				// A legacy non-transactional mailing can be activated before its letters are visible.
				MailingTable::updateChainTrigger($campaignId);
				Job::actualizeByCampaignId($campaignId);
			}
			if ($userTemplateIds)
			{
				sort($userTemplateIds, SORT_NUMERIC);
				Application::getInstance()->addBackgroundJob(static function () use ($userTemplateIds): void {
					foreach ($userTemplateIds as $templateId)
					{
						TemplateTable::incUseCount($templateId);
					}
				});
			}

			return $result;
		}
		finally
		{
			if ($campaignId > 0)
			{
				unset(self::$initializingPresets[$campaignId]);
			}
			if (!$saved)
			{
				$connection->rollbackTransaction();
				self::cleanFailedPreset($campaignId, $letterIds, $messageIds);
			}
		}
	}

	private static function cleanFailedPreset(int $campaignId, array $letterIds, array $messageIds): void
	{
		// Old installs may still have tables whose writes survive a rollback.
		if ($campaignId > 0)
		{
			$filter = ['=MAILING_ID' => $campaignId];
			$letters = MailingChainTable::getList(['select' => ['ID'], 'filter' => $filter])->fetchAll();
			$letterIds = array_unique([...$letterIds, ...array_column($letters, 'ID')]);
			if ($letterIds)
			{
				MailingTriggerTable::deleteList(['@MAILING_CHAIN_ID' => $letterIds]);
			}
			if ($letters)
			{
				MailingChainTable::deleteList($filter);
			}
			if (MailingTable::getRowById($campaignId))
			{
				MailingTable::delete($campaignId);
			}
		}

		foreach ($messageIds as $messageId)
		{
			MessageFieldTable::deleteByMessageId($messageId);
			MessageUtmTable::deleteByMessageId($messageId);
			Message::removeById($messageId);
		}
	}

	/**
	 * Get default data.
	 *
	 * @return array
	 */
	protected function getDefaultData()
	{
		return [
			'ACTIVE' => 'N',
			'IS_TRIGGER' => 'Y',
			'SITE_ID' => SITE_ID,
		] + parent::getDefaultData();
	}

	/**
	 * Get list.
	 *
	 * @param array $parameters Parameters.
	 * @return \Bitrix\Main\DB\Result
	 */
	public static function getList(array $parameters = [])
	{
		if (!isset($parameters['filter']))
		{
			$parameters['filter'] = [];
		}
		$parameters['filter']['=IS_TRIGGER'] = 'Y';

		return MailingTable::getList($parameters);
	}

	/**
	 * Get chain.
	 *
	 * @return Chain
	 */
	public function getChain()
	{
		if (!$this->chain)
		{
			$this->chain = (new Chain)->load($this->getId());
		}

		return $this->chain;
	}
}
