<?php

use Bitrix\Crm\Activity\Mail\Message;
use Bitrix\Crm\Activity\Provider\Email;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use Bitrix\Crm\V2\Internal\Service\PaySystem\PrintOperation;
use Bitrix\Main\Config;
use Bitrix\Main\Localization\Loc;
use Bitrix\Mail\Integration\AI;
use Bitrix\Main\Loader;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();

Loc::loadMessages($_SERVER['DOCUMENT_ROOT'] . '/bitrix/components/bitrix/crm.activity.editor/ajax.php');
Loc::loadMessages(__FILE__);

class CrmActivityEmailComponent extends CBitrixComponent
{

	public function executeComponent()
	{
		global $APPLICATION;

		\CModule::includeModule('socialnetwork');
		\CJSCore::init(array('socnetlogdest', 'admin_interface'));

		$this->arParams['PATH_TO_DEAL_DETAILS'] = \CrmCheckPath(
			'PATH_TO_DEAL_DETAILS',
			$this->arParams['PATH_TO_DEAL_DETAILS'] ?? '',
			$APPLICATION->getCurPage().'?deal_id=#deal_id#&details'
		);

		$action = !empty($this->arParams['ACTION']) ? $this->arParams['ACTION'] : 'create';
		switch(mb_strtolower($action))
		{
			case 'view':
				$this->executeView();
			default:
				$this->executeEdit();
		}
	}

	protected function executeEdit()
	{
		global $USER;

		if (!\CCrmSecurityHelper::isAuthorized())
		{
			return;
		}

		$activity = $this->arParams['~ACTIVITY'];

		if (($activity['ID'] ?? null) > 0)
		{
			return;
		}

		$siteNameFormat = \CSite::getNameFormat();

		$userFields = \Bitrix\Main\UserTable::getList(array(
			'select' => array('ID', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'LOGIN', 'PERSONAL_PHOTO'),
			'filter' => array('=ID' => $USER->getId()),
		))->fetch();
		$userImage = \CFile::resizeImageGet(
			$userFields['PERSONAL_PHOTO'], array('width' => 38, 'height' => 38),
			BX_RESIZE_IMAGE_EXACT, false
		);
		$this->arParams['USER_IMAGE'] = !empty($userImage['src']) ? $userImage['src'] : '';
		$this->arParams['USER_FULL_NAME'] = \CUser::formatName($siteNameFormat, $userFields, true, false);

		$templates = array();
		$templatesWithType = [];

		$res = \CCrmMailTemplate::getUserAvailableTemplatesList((int)$activity['OWNER_TYPE_ID']);

		while ($item = $res->fetch())
		{
			$templates[] = array(
				'id'         => $item['ID'],
				'title'      => $item['TITLE'],
				'scope'      => $item['SCOPE'],
				'entityType' => \CCrmOwnerType::resolveName($activity['OWNER_TYPE_ID']),
			);

			$entityType = \CCrmOwnerType::resolveName($item['ENTITY_TYPE_ID']);

			$templatesWithType[] = [
				'id'         => $item['ID'],
				'title'      => $item['TITLE'],
				'scope'      => $item['SCOPE'],
				'entityType' => $entityType,
			];
		}

		$activity['INITIAL_OWNER_TYPE_ID'] = $activity['OWNER_TYPE_ID'];
		$activity['INITIAL_OWNER_TYPE'] = \CCrmOwnerType::resolveName($activity['OWNER_TYPE_ID']);
		$activity['INITIAL_OWNER_ID'] = $activity['OWNER_ID'];

		$activity['CALENDAR_SHARING_URL'] = self::getCrmCalendarSharingLink($activity['INITIAL_OWNER_ID'], $activity['INITIAL_OWNER_TYPE_ID']);

		$activity['BINDINGS'] = empty($activity['BINDINGS']) ? array() : (array) $activity['BINDINGS'];
		$activity['COMMUNICATIONS'] = empty($activity['COMMUNICATIONS']) ? array() : (array) $activity['COMMUNICATIONS'];
		$activity['STORAGE_ELEMENT_IDS'] = empty($activity['STORAGE_ELEMENT_IDS']) ? array() : (array) $activity['STORAGE_ELEMENT_IDS'];

		if (empty($activity['DESCRIPTION_HTML']) && !empty($activity['DESCRIPTION']))
		{
			$activity['DESCRIPTION_HTML'] = Email::getDescriptionHtmlByActivityFields($activity);
		}

		if (empty($activity['__parent']))
		{
			$pdfFileId = false;
			$quotePrintOperation = null;
			$invoicePrintOperation = null;

			if (\CCrmOwnerType::Invoice == $activity['OWNER_TYPE_ID'] && $activity['OWNER_ID'] > 0)
			{
				$invoice = \CCrmInvoice::getById($activity['OWNER_ID']);

				$activity['OWNER_TYPE_ID'] = 0;
				$activity['OWNER_ID'] = 0;

				if (!empty($invoice))
				{
					if ($invoice['UF_DEAL_ID'] > 0)
					{
						$activity['OWNER_TYPE_ID'] = \CCrmOwnerType::Deal;
						$activity['OWNER_ID'] = $invoice['UF_DEAL_ID'];
					}

					// remove (old version) suffix from message to a client
					$activity['SUBJECT'] = sprintf(
						'%s %s', \CCrmOwnerType::getDescription(\CCrmOwnerType::SmartInvoice), $invoice['ACCOUNT_NUMBER']
					);

					// encapsulate to StorageManager
					if (!empty($activity['STORAGE_ELEMENT_IDS']));
					else if ($activity['STORAGE_TYPE_ID'] == \Bitrix\Crm\Integration\StorageType::Disk)
					{
						$invoicePrintOperation = new PrintOperation('invoice', 'email_attachment', 'activity_email_invoice');
						$pdfFileId = $invoicePrintOperation->run(static fn() => \CCrmInvoice::savePdf($invoice['ID']));
					}
				}
			}
			else if (\CCrmOwnerType::Quote == $activity['OWNER_TYPE_ID'] && $activity['OWNER_ID'] > 0)
			{
				$quote = \CCrmQuote::getById($activity['OWNER_ID']);

				if (!empty($quote))
				{
					if ($quote['DEAL_ID'] > 0)
					{
						$activity['BINDINGS'][] = [
							'OWNER_TYPE_ID' => \CCrmOwnerType::Deal,
							'OWNER_ID' => $quote['DEAL_ID'],
						];
					}

					$activity['SUBJECT'] = $quote['TITLE'] ?: sprintf(
						'%s %s', \CCrmOwnerType::getDescription(\CCrmOwnerType::Quote), $quote['ID']
					);

					if (!empty($activity['STORAGE_ELEMENT_IDS']));
					else if ($activity['STORAGE_TYPE_ID'] == \Bitrix\Crm\Integration\StorageType::Disk)
					{
						$quotePrintOperation = new PrintOperation('quote', 'email_attachment', 'activity_email_quote');
						$pdfFileId = $quotePrintOperation->run(static function () use ($activity, $quote) {
							if (!empty($activity['__owner_psid']) && $activity['__owner_psid'] > 0)
							{
								return \CCrmQuote::savePdf($quote['ID'], $activity['__owner_psid']);
							}

							$paySystems = \CCrmPaySystem::getPaySystems($quote['PERSON_TYPE_ID']);
							if (is_array($paySystems))
							{
								foreach ($paySystems as $item)
								{
									$itemActionFile = $item['~PSA_ACTION_FILE'] ?? '';
									if (preg_match('/quote(_\w+)*$/iu', $itemActionFile))
									{
										$fileId = \CCrmQuote::savePdf($quote['ID'], $item['~ID']);
										if ($fileId > 0)
										{
											return $fileId;
										}
									}
								}
							}

							return false;
						});
					}
				}
			}

			if ($pdfFileId > 0)
			{
				if ($pdfFile = \CFile::getFileArray($pdfFileId))
				{
					// encapsulate to StorageManager
					$storageElementId = \Bitrix\Crm\Integration\StorageManager::saveEmailAttachment(
						$pdfFile,
						\Bitrix\Crm\Integration\StorageType::Disk
					);
				}
				if ($storageElementId > 0)
				{
					$storageElement = \Bitrix\Disk\File::loadById($storageElementId, array('STORAGE'));

					if (
						($quotePrintOperation === null && $invoicePrintOperation === null)
						|| ($storageElement !== null && $storageElement->getId() > 0)
					)
					{
						$diskRightsManager = \Bitrix\Disk\Driver::getInstance()->getRightsManager();
						$rightsSaved = $diskRightsManager->append(
							$storageElement,
							array(array(
								'ACCESS_CODE' => 'U'.$USER->getId(),
								'TASK_ID' => $diskRightsManager->getTaskIdByName(\Bitrix\Disk\RightsManager::TASK_READ),
							))
						);

						if (($quotePrintOperation === null && $invoicePrintOperation === null) || $rightsSaved)
						{
							$activity['STORAGE_ELEMENT_IDS'][] = $storageElementId;
							$quotePrintOperation?->complete();
							$invoicePrintOperation?->complete();
						}
					}
				}
			}
		}
		else
		{
			$activity['DESCRIPTION_HTML'] = Email::getMessageQuote($activity['__parent'], $this->arParams['~ACTIVITY']['DESCRIPTION_HTML'] ?? '', true, true);
			$activity['__message_type'] = !empty($activity['__message_type'])? mb_strtoupper($activity['__message_type']) : '';
			switch ($activity['__message_type'])
			{
				case 'FWD':
					$subjectPrefix = 'Fwd';
					$activity['OWNER_TYPE_ID'] = $activity['__parent']['OWNER_TYPE_ID'];
					$activity['OWNER_ID'] = $activity['__parent']['OWNER_ID'];
					$activity['HIDE_EMPTY_CONTACT_ERROR'] = !empty($activity['COMMUNICATIONS']);
					$activity['FORWARDED_ID'] = $activity['__parent']['ID'];
					$activity['BINDINGS'] = $activity['__parent']['BINDINGS'];
					$activity['STORAGE_TYPE_ID'] = $activity['__parent']['STORAGE_TYPE_ID'];
					$activity['~STORAGE_ELEMENT_IDS'] = $activity['__parent']['~STORAGE_ELEMENT_IDS'];
					$activity['STORAGE_ELEMENT_IDS'] = $activity['__parent']['STORAGE_ELEMENT_IDS'];
					$activity['COMMUNICATIONS'] = array();
					break;
				case 'RE':
					$subjectPrefix = 'Re';
					$activity['OWNER_TYPE_ID'] = $activity['__parent']['OWNER_TYPE_ID'];
					$activity['OWNER_ID'] = $activity['__parent']['OWNER_ID'];
					$activity['REPLIED_ID'] = $activity['__parent']['ID'];
					$activity['BINDINGS'] = $activity['__parent']['BINDINGS'];
					$activity['STORAGE_TYPE_ID'] = $activity['__parent']['STORAGE_TYPE_ID'];
					$activity['~STORAGE_ELEMENT_IDS'] = $activity['__parent']['~STORAGE_ELEMENT_IDS'];
					$activity['STORAGE_ELEMENT_IDS'] = $activity['__parent']['STORAGE_ELEMENT_IDS'];
					break;
				default:
					$activity['COMMUNICATIONS'] = array();
			}

			if (!empty($subjectPrefix))
			{
				$activity['SUBJECT'] = preg_replace(
					sprintf('/^(%s:\s*)?/i', preg_quote($subjectPrefix)),
					sprintf('%s: ', $subjectPrefix),
					$activity['SUBJECT']
				);
			}
		}

		if (\CCrmActivityStorageType::Disk != $activity['STORAGE_TYPE_ID'])
			$activity['STORAGE_ELEMENT_IDS'] = array();

		\CCrmActivity::prepareStorageElementIds($activity);
		\CCrmActivity::prepareStorageElementInfo($activity);

		$storageRightsToRevoke = array();
		if (\CCrmActivityStorageType::Disk == $activity['STORAGE_TYPE_ID'] && \CModule::includeModule('disk'))
		{
			$diskSecurityContext = new \Bitrix\Disk\Security\DiskSecurityContext($USER->getId());
			$diskRightsManager = \Bitrix\Disk\Driver::getInstance()->getRightsManager();
			foreach ($activity['STORAGE_ELEMENT_IDS'] as $item)
			{
				$storageElement = \Bitrix\Disk\File::loadById($item, array('STORAGE'));
				if ($storageElement && $storageElement->getStorage()->isUseInternalRights() && !$storageElement->canRead($diskSecurityContext))
				{
					$diskRightsManager->append(
						$storageElement,
						array(array(
							'ACCESS_CODE' => 'U'.$USER->getId(),
							'TASK_ID' => $diskRightsManager->getTaskIdByName(\Bitrix\Disk\RightsManager::TASK_READ),
						))
					);

					\Bitrix\Crm\Integration\StorageManager::registerInterRequestFile($item, \Bitrix\Crm\Integration\StorageType::Disk);
					$storageRightsToRevoke[] = array($storageElement, array('U'.$USER->getId()));
				}
			}
		}

		if (\CCrmOwnerType::Deal == $activity['OWNER_TYPE_ID'] && $activity['OWNER_ID'] > 0)
		{
			$activity['BINDINGS'][] = array(
				'OWNER_TYPE_ID' => $activity['OWNER_TYPE_ID'],
				'OWNER_ID' => $activity['OWNER_ID'],
			);
		}

		$readableEntities = self::loadReadableEntities(array_merge(
			$activity['COMMUNICATIONS'],
			$activity['__communications'] ?? [],
		));
		foreach ($activity['COMMUNICATIONS'] as $k => $item)
		{
			self::prepareCommunicationView($item, $readableEntities);
			$activity['COMMUNICATIONS'][$k] = $item;
		}

		if (!empty($activity['__communications']))
		{
			foreach ($activity['__communications'] as $k => $item)
			{
				self::prepareCommunicationView($item, $readableEntities);
				$activity['__communications'][$k] = $item;
			}
		}

		$bindings = array(
			\CCrmOwnerType::Deal => array(),
		);
		foreach ($activity['BINDINGS'] as $item)
		{
			if (\CCrmOwnerType::Deal != $item['OWNER_TYPE_ID'])
				continue;

			$bindings[$item['OWNER_TYPE_ID']][] = $item['OWNER_ID'];
		}

		$docsBindings = array();
		foreach ($bindings as $typeId => $ids)
		{
			if (empty($ids))
				continue;

			switch ($typeId)
			{
				case \CCrmOwnerType::Deal:
				{
					$res = \CCrmDeal::getListEx(
						array(),
						array('@ID' => $ids),
						false, false,
						array('ID', 'TITLE', 'COMPANY_TITLE', 'CONTACT_NAME', 'CONTACT_SECOND_NAME', 'CONTACT_LAST_NAME')
					);
					while ($deal = $res->fetch())
					{
						$docsBindings[] = array(
							'OWNER_TYPE_ID' => \CCrmOwnerType::Deal,
							'OWNER_ID'      => $deal['ID'],
							'DOC_NAME'      => \CCrmOwnerType::getDescription(\CCrmOwnerType::Deal),
							'DOC_URL'       => \CComponentEngine::makePathFromTemplate(
								$this->arParams['PATH_TO_DEAL_DETAILS'],
								array('deal_id' => $deal['ID'])
							),
							'TITLE'         => $deal['TITLE'],
							'DESCRIPTION'   => join(', ', array_filter(array(
								$deal['COMPANY_TITLE'],
								\CUser::formatName(
									$siteNameFormat,
									array(
										'LOGIN'       => '',
										'NAME'        => $deal['CONTACT_NAME'],
										'SECOND_NAME' => $deal['CONTACT_SECOND_NAME'],
										'LAST_NAME'   => $deal['CONTACT_LAST_NAME'],
									),
									false, false
								)
							))),
						);
					}
				} break;
			}
		}

		$activity['REPLY_TO']  = array();
		$activity['REPLY_ALL'] = array();
		$activity['REPLY_CC']  = array();

		if (!empty($activity['__parent']) && 'RE' == $activity['__message_type'])
			\CrmActivityEmailComponent::prepareActivityRcpt($activity, $activity['__parent']);

		$this->arParams['MAILBOXES'] = static::prepareMailboxes();
		$this->arParams['ACTIVITY'] = $activity;
		$this->arParams['DOCS_BINDINGS'] = $docsBindings;
		$this->arParams['DOCS_READONLY'] = (\CCrmOwnerType::Lead == $activity['OWNER_TYPE_ID'] || \CCrmOwnerType::DealRecurring == $activity['OWNER_TYPE_ID']);
		$this->arParams['TEMPLATES'] = $templates;
		$this->arParams['TEMPLATES_WITH_TYPE'] = $templatesWithType;

		$saveLastUsedTemplate = \CUserOptions::GetOption('crm', 'save_last_used_mail_template');
		$lastUsedTemplateID = \CCrmMailTemplate::GetLastUsedTemplateID(\CCrmOwnerType::Deal);

		$this->arParams['SAVE_LAST_USED_TEMPLATE'] = $saveLastUsedTemplate;

		if($saveLastUsedTemplate === 'Y' && $lastUsedTemplateID > 0)
		{
			foreach ($templates as $template)
			{
				if((int)$template['id'] === $lastUsedTemplateID)
				{
					$this->arParams['LAST_USED_TEMPLATE_TITLE'] = $template['title'];
					$this->arParams['LAST_USED_TEMPLATE_ID'] = $lastUsedTemplateID;
					break;
				}
			}
		}

		$this->arParams['COPILOT_PARAMS'] = self::prepareCopilotParams($USER->getId());

		$this->includeComponentTemplate('edit');

		$diskRightsManager = \Bitrix\Disk\Driver::getInstance()->getRightsManager();
		foreach ($storageRightsToRevoke as $item)
			call_user_func_array(array($diskRightsManager, 'revokeByAccessCodes'), $item);
	}

	protected function executeView()
	{
		global $APPLICATION, $USER;

		$activity = $this->arParams['~ACTIVITY'];
		if (empty($activity))
		{
			return;
		}

		$authorId = Message::getAssociatedUser($activity)['id'];
		$userId = $USER->getId();
		//To display a photo of the current user in the form of a reply to a message
		$authIds = [$userId];
		if ($authorId !== 0)
		{
			$authIds[] = $authorId;
		}

		$pageSize = (int)($this->arParams['PAGE_SIZE'] ?? 0);
		if ($pageSize < 1 || $pageSize > 100)
		{
			$this->arParams['PAGE_SIZE'] = ($pageSize = 5);
		}

		$actIds  = array();

		$res = \CCrmActivity::getList(
			array(
				'START_TIME' => 'DESC',
				'ID'         => 'DESC',
			),
			array(
				'!ID'          => $activity['ID'],
				'THREAD_ID'    => $activity['THREAD_ID'],
				'<=START_TIME' => $activity['START_TIME'],
			),
			false, false,
			array('ID', 'OWNER_TYPE_ID', 'OWNER_ID', 'SUBJECT', 'START_TIME', 'DIRECTION', 'COMPLETED', 'SETTINGS'),
			array('QUERY_OPTIONS' => array('OFFSET' => 0, 'LIMIT' => $pageSize))
		);

		$this->arResult['LOG']['B'] = array();
		while ($item = $res->fetch())
		{
			$this->arResult['LOG']['B'][] = $item;

			if ($item['DIRECTION'] == \CCrmActivityDirection::Incoming)
			{
				$actIds[] = $item['ID'];
			}
			else
			{
				$itemAuthorId = Message::getAssociatedUser($item)['id'];
				if ($itemAuthorId !== 0)
				{
					$authIds[] = $itemAuthorId;
				}
			}
		}

		$res = \CCrmActivity::getList(
			array(
				'START_TIME' => 'ASC',
				'ID'         => 'ASC',
			),
			array(
				'!ID'         => $activity['ID'],
				'THREAD_ID'   => $activity['THREAD_ID'],
				'>START_TIME' => $activity['START_TIME'],
			),
			false, false,
			array('ID', 'OWNER_TYPE_ID', 'OWNER_ID', 'SUBJECT', 'START_TIME', 'DIRECTION', 'COMPLETED', 'SETTINGS'),
			array('QUERY_OPTIONS' => array('OFFSET' => 0, 'LIMIT' => $pageSize))
		);

		$this->arResult['LOG']['A'] = array();
		while ($item = $res->fetch())
		{
			$this->arResult['LOG']['A'][] = $item;

			if ($item['DIRECTION'] == \CCrmActivityDirection::Incoming)
			{
				$actIds[] = $item['ID'];
			}
			else
			{
				$itemAuthorId = Message::getAssociatedUser($item)['id'];
				if ($itemAuthorId !== 0)
				{
					$authIds[] = $itemAuthorId;
				}
			}
		}

		$this->arResult['LOG']['A'] = array_reverse($this->arResult['LOG']['A']);

		// The letter closed to the user is not opened; the closed ones of its chain are not listed.
		$closedLetterIds = self::closedLettersOf(array_merge(
			[(int)$activity['ID']],
			array_column($this->arResult['LOG']['A'], 'ID'),
			array_column($this->arResult['LOG']['B'], 'ID'),
		));
		if (isset($closedLetterIds[(int)$activity['ID']]))
		{
			unset($this->arResult['LOG']);

			return;
		}
		$this->arResult['LOG'] = array_map(
			static fn(array $log): array => self::withoutLetters($log, $closedLetterIds),
			$this->arResult['LOG'],
		);
		$actIds = array_values(array_filter($actIds, static fn($id): bool => !isset($closedLetterIds[(int)$id])));

		$clients = array();

		if (!empty($actIds))
		{
			$res = \CCrmActivity::getCommunicationList(
				array('ID' => 'ASC'),
				array('ACTIVITY_ID' => $actIds),
				false, false,
				array()
			);

			while ($item = $res->fetch())
			{
				if (array_key_exists($item['ACTIVITY_ID'], $clients))
					continue;

				$clients[$item['ACTIVITY_ID']] = $item;
			}

			$readableEntities = self::loadReadableEntities($clients);
			foreach ($clients as $activityId => $item)
			{
				self::prepareCommunicationView($item, $readableEntities);
				$clients[$activityId] = $item;
			}
		}

		$res = \Bitrix\Main\UserTable::getList(array(
			'select' => array('ID', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'LOGIN', 'PERSONAL_PHOTO'),
			'filter' => array('=ID' => array_unique($authIds)),
		));

		$authors = array();
		$nameFormat = \CSite::getNameFormat();
		while ($item = $res->fetch())
		{
			$item['NAME_FORMATTED'] = \CUser::formatName($nameFormat, $item, true, false);

			$authors[$item['ID']] = $item;
		}

		$trackingAvailable = Config\Option::get('main', 'track_outgoing_emails_read', 'Y') == 'Y';

		foreach ($this->arResult['LOG'] as $k => $log)
		{
			foreach ($log as $i => $item)
			{
				if ($item['DIRECTION'] == \CCrmActivityDirection::Incoming)
				{
					$item['LOG_TITLE'] = $clients[$item['ID']]['TITLE'];
					$item['LOG_IMAGE'] = $clients[$item['ID']]['IMAGE_URL'];
				}
				else
				{
					$itemAuthorId = Message::getAssociatedUser($item)['id'];

					if (!empty($authors[$itemAuthorId]) && !array_key_exists('IMAGE_URL', $authors[$itemAuthorId]))
					{
						$preview = \CFile::resizeImageGet(
							$authors[$itemAuthorId]['PERSONAL_PHOTO'], array('width' => 38, 'height' => 38),
							BX_RESIZE_IMAGE_EXACT, false
						);

						$authors[$itemAuthorId]['IMAGE_URL'] = $preview['src'];
					}

					$item['LOG_TITLE'] = $authors[$itemAuthorId]['NAME_FORMATTED'] ?: $item['SETTINGS']['EMAIL_META']['__email'];
					$item['LOG_IMAGE'] = $authors[$itemAuthorId]['IMAGE_URL'];
				}

				$item['__trackable'] = isset($item['SETTINGS']['IS_BATCH_EMAIL']) && !$item['SETTINGS']['IS_BATCH_EMAIL'];
				$item['__trackable'] *= $trackingAvailable || $item['SETTINGS']['READ_CONFIRMED'] > 0;

				$this->arResult['LOG'][$k][$i] = $item;
			}
		}

		foreach (array($authorId, $userId) as $uid)
		{
			if (!empty($authors[$uid]) && !array_key_exists('IMAGE_URL', $authors[$uid]))
			{
				$preview = \CFile::resizeImageGet(
					$authors[$uid]['PERSONAL_PHOTO'], array('width' => 38, 'height' => 38),
					BX_RESIZE_IMAGE_EXACT, false
				);

				$authors[$uid]['IMAGE_URL'] = $preview['src'];
			}
		}

		$activity['__author'] = $authors[$authorId];

		$templates = [];

		$res = \CCrmMailTemplate::getUserAvailableTemplatesList((int)$activity['OWNER_TYPE_ID']);

		while ($item = $res->fetch())
		{
			$entityType = \CCrmOwnerType::resolveName($item['ENTITY_TYPE_ID']);

			$templates[] = [
				'id' => $item['ID'],
				'title' => $item['TITLE'],
				'scope' => $item['SCOPE'],
				'entityType' => $entityType,
			];
		}

		$userFields = \Bitrix\Main\UserTable::getList(array(
			'select' => array('ID', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'LOGIN', 'PERSONAL_PHOTO'),
			'filter' => array('=ID' => $USER->getId()),
		))->fetch();
		$this->arParams['USER_FULL_NAME'] = \CUser::formatName($nameFormat, $userFields, true, false);

		$this->arParams['MAILBOXES'] = static::prepareMailboxes();
		$this->arParams['ACTIVITY']  = $activity;
		$this->arParams['TEMPLATES'] = $templates;

		$this->includeComponentTemplate('slider');
	}

	/**
	 * The letters among the activities that are closed to the user of the hit: a letter of a record whose client
	 * is closed to him is no letter of his - the window does not open it, the chain does not list it.
	 *
	 * @param int[] $activityIds
	 * @return array<int, true>
	 */
	public static function closedLettersOf(array $activityIds): array
	{
		return FormActivityConcealment::forHitReader((int)\CCrmSecurityHelper::GetCurrentUserID())
			->closedLetterIdsOf($activityIds)
		;
	}

	/**
	 * @param list<array<string, mixed>> $log the letters of a chain
	 * @param array<int, true> $letterIds
	 * @return list<array<string, mixed>>
	 */
	public static function withoutLetters(array $log, array $letterIds): array
	{
		return array_values(array_filter(
			$log,
			static fn(array $item): bool => !isset($letterIds[(int)($item['ID'] ?? 0)]),
		));
	}

	public static function prepareActivityRcpt(&$activity, $parent = null)
	{
		$author    = (array) $activity['__author'];
		$settings  = !empty($parent['SETTINGS']) ? $parent['SETTINGS'] : $activity['SETTINGS'];
		$direction = !empty($parent['DIRECTION']) ? $parent['DIRECTION'] : $activity['DIRECTION'];

		$communications = array();
		if (!empty($activity['COMMUNICATIONS']) && is_array($activity['COMMUNICATIONS']))
		{
			foreach ($activity['COMMUNICATIONS'] as $item)
			{
				$id = sprintf(
					'CRM%s%u:%s',
					\CCrmOwnerType::resolveName($item['ENTITY_TYPE_ID']),
					$item['ENTITY_ID'],
					hash('crc32b', $item['TYPE'].':'.$item['VALUE'])
				);
				$communications[$id] = $item;
			}
		}

		$activity['COMMUNICATIONS'] = array_values($communications);

		$activityEmailMeta = array(
			'__email' => null,
			'from'    => array(),
			'replyTo' => array(),
			'to'      => array(),
			'cc'      => array(),
			'bcc'     => array(),
		);
		if (!empty($settings['EMAIL_META']))
		{
			$activityEmailMeta = array_merge($activityEmailMeta, $settings['EMAIL_META']);
			foreach ($activityEmailMeta as $field => $value)
			{
				if (!in_array($field, array('from', 'replyTo', 'to', 'cc', 'bcc')))
					continue;

				$result = array();
				$list = is_array($value) ? $value : explode(',', $value);
				foreach ($list as $item)
				{
					$address = new \Bitrix\Main\Mail\Address($item);
					if ($address->validate())
					{
						$result[] = $address->getEmail();
					}

					if ($field === 'from')
					{
						$activityEmailMeta['senderName'] = $address->getName();
					}
				}

				$activityEmailMeta[$field] = $result;
			}
		}

		$isActivityIncoming = \CCrmActivityDirection::Incoming == $direction;
		$readableEntities = self::loadReadableEntities($activity['COMMUNICATIONS']);

		// FROM for display
		{
			if ($isActivityIncoming)
			{
				if (count($activity['COMMUNICATIONS']) > 1)
				{
					foreach (array('from', 'replyTo') as $field)
					{
						foreach ($activity['COMMUNICATIONS'] as $item)
						{
							if (
								in_array(mb_strtolower($item['VALUE']), $activityEmailMeta[$field])
								&& self::hasEntityViewUrl($item, $readableEntities)
							)
							{
								$fromItem = self::selectPreferredCommunication($fromItem ?? [], $item, $readableEntities);
							}
						}

						if (!empty($fromItem))
							break;
					}
				}

				if (empty($fromItem))
					$fromItem = reset($activity['COMMUNICATIONS']) ?: [];

				$activity['ITEM_IMAGE'] = $fromItem['IMAGE_URL'] ?? null;

				$activity['ITEM_FROM_URL']   = self::getEntityViewUrl($fromItem, $readableEntities) ?: null;
				$activity['ITEM_FROM_TITLE'] = $fromItem['TITLE'] ?? null;
				$activity['ITEM_FROM_EMAIL'] = ($fromItem['TITLE'] ?? null) != ($fromItem['VALUE'] ?? null)
					? $fromItem['VALUE'] : null;
			}
			else
			{
				$activity['ITEM_IMAGE'] = $author['IMAGE_URL'];

				$activity['ITEM_FROM_TITLE'] = $activityEmailMeta['senderName'] ?? $author['NAME_FORMATTED'] ?? $activityEmailMeta['__email'];
				$activity['ITEM_FROM_EMAIL'] = $activityEmailMeta['__email'] != $activity['ITEM_FROM_TITLE']
					? $activityEmailMeta['__email'] : null;
				$activity['ITEM_FROM_URL']   = null;
			}
		}

		// rcpt
		{

			$activity['ITEM_TO']  = array();
			$activity['ITEM_CC']  = array();
			$activity['ITEM_BCC'] = array();

			$activity['REPLY_TO']  = array();
			$activity['REPLY_ALL'] = array();
			$activity['REPLY_CC']  = array();

			$unknownEmails = array();

			$replyField = !empty($activityEmailMeta['replyTo']) ? 'replyTo' : 'from';
			$toField = $isActivityIncoming ? $replyField : 'to';
			foreach (array($replyField, 'to', 'cc', 'bcc') as $field)
			{
				if (!empty($activityEmailMeta[$field]))
				{
					$foundEmails = array();
					$foundRecipientViews = [];
					$foundRecipients = [];
					foreach ($activity['COMMUNICATIONS'] as $k => $item)
					{
						if (in_array(mb_strtolower($item['VALUE']), $activityEmailMeta[$field]))
						{
							$foundEmails[] = mb_strtolower($item['VALUE']);

							$email = mb_strtolower($item['VALUE']);
							$foundRecipients[$email] = self::selectPreferredCommunication(
								$foundRecipients[$email] ?? [],
								$item,
								$readableEntities,
							);
							if (!$isActivityIncoming)
							{
								$itemView = self::prepareRecipientView($item, $readableEntities);
								if ($field == 'to')
									$activity['ITEM_TO'][] = $itemView;
								if ($field == 'cc')
									$activity['ITEM_CC'][] = $itemView;
								if ($field == 'bcc')
									$activity['ITEM_BCC'][] = $itemView;
							}

							if ($field == 'to' || $isActivityIncoming && $field == $replyField)
								$activity['REPLY_ALL'][$k] = $item;
							if ($field == $toField)
								$activity['REPLY_TO'][$k] = $item;
							if ($field == 'cc')
								$activity['REPLY_CC'][$k] = $item;
						}
					}

					if ($isActivityIncoming)
					{
						foreach ($foundRecipients as $email => $recipient)
						{
							$foundRecipientViews[$email] = self::prepareRecipientView($recipient, $readableEntities);
						}

						foreach ($activityEmailMeta[$field] as $item)
						{
							$itemView = $foundRecipientViews[mb_strtolower($item)] ?? array('TITLE' => $item);

							if ($field != $replyField)
							{
								if ($item == mb_strtolower(trim($activityEmailMeta['__email'])))
								{
									$itemView = array('TITLE' => $item, 'IMAGE' => $author['IMAGE_URL']);
								}
							}

							if ($field == 'to')
								$activity['ITEM_TO'][] = $itemView;
							if ($field == 'cc')
								$activity['ITEM_CC'][] = $itemView;
							if ($field == 'bcc')
								$activity['ITEM_BCC'][] = $itemView;
						}
					}

					foreach (array_diff($activityEmailMeta[$field], $foundEmails) as $item)
					{
						if ($isActivityIncoming)
						{
							if ($field != $replyField)
							{
								if ($item == mb_strtolower(trim($activityEmailMeta['__email'])))
									continue;
							}

							if ($field != 'cc' && $field != 'bcc')
								$activity['REPLY_ALL'][$item] = $item;
						}
						else
						{
							if ($field == 'to')
								$activity['ITEM_TO'][] = array('TITLE' => $item);
							if ($field == 'cc')
								$activity['ITEM_CC'][] = array('TITLE' => $item);
							if ($field == 'bcc')
								$activity['ITEM_BCC'][] = array('TITLE' => $item);
						}

						if ($field == 'to')
							$activity['REPLY_ALL'][$item] = $item;
						if ($field == $toField)
							$activity['REPLY_TO'][$item] = $item;
						if ($field == 'cc')
							$activity['REPLY_CC'][$item] = $item;

						$unknownEmails[] = $item;
					}
				}
			}

			if (empty($activityEmailMeta[$toField]))
			{
				$activity['REPLY_TO'] = $activity['COMMUNICATIONS'];

				if (empty($activityEmailMeta['cc']) && empty($activityEmailMeta['bcc']))
				{
					$activity['REPLY_ALL'] = $activity['COMMUNICATIONS'];
				}
				else
				{
					if ($isActivityIncoming)
					{
						if (!empty($activityEmailMeta['__email']))
						{
							$replyToEmail = mb_strtolower(trim($activityEmailMeta['__email']));
						}
						else
						{
							$mailboxes = \CrmActivityEmailComponent::prepareMailboxes();
							$mailbox = reset($mailboxes);

							$replyToEmail = $mailbox['email'];
						}

						// @TODO: may be use cc/bcc?
						$activity['REPLY_TO'] = array(
							array(
								'TYPE'  => 'EMAIL',
								'VALUE' => $replyToEmail,
							)
						);
					}
				}
			}

			if (empty($activityEmailMeta['to']) && empty($activityEmailMeta['cc']) && empty($activityEmailMeta['bcc']))
			{
				if ($isActivityIncoming)
				{
					$activity['ITEM_TO'] = array(array(
						'IMAGE' => $author['IMAGE_URL'],
						'TITLE' => !empty($activityEmailMeta['__email'])
							? mb_strtolower(trim($activityEmailMeta['__email']))
							: $author['NAME_FORMATTED'],
					));
				}
				else
				{
					foreach ($activity['COMMUNICATIONS'] as $item)
					{
						$activity['ITEM_TO'][] = self::prepareRecipientView($item, $readableEntities);
					}
				}
			}
		}

		// unknown rcpt
		$suggested = array();
		if (!empty($unknownEmails))
		{
			$subFilter = array();
			$entityNames = array(
				\CCrmOwnerType::LeadName,
				\CCrmOwnerType::ContactName,
				\CCrmOwnerType::CompanyName,
			);
			foreach ($unknownEmails as $item)
			{
				foreach ($entityNames as $entityName)
				{
					$subFilter[] = array(
						'ENTITY_ID' => $entityName,
						'RAW_VALUE' => $item,
					);
				}
			}

			$res = \CCrmFieldMulti::getList(
				array(),
				array(
					'TYPE_ID'   => 'EMAIL',
					'FILTER'    => $subFilter,
				)
			);

			$candidates = [];
			while ($item = $res->fetch())
			{
				$itemTypeId = \CCrmOwnerType::resolveId($item['ENTITY_ID']);
				$itemEmail = mb_strtolower(trim($item['VALUE']));
				$candidates[] = array(
					'ENTITY_ID'      => (int) $item['ELEMENT_ID'],
					'ENTITY_TYPE_ID' => $itemTypeId,
					'VALUE'          => $itemEmail,
					'TYPE'           => 'EMAIL',
				);
			}

			$readableEntities = self::loadReadableEntities($candidates, $readableEntities);
			foreach ($candidates as $candidate)
			{
				if (!self::hasEntityViewUrl($candidate, $readableEntities))
				{
					continue;
				}

				$itemEmail = $candidate['VALUE'];
				$suggested[$itemEmail] = self::selectPreferredCommunication(
					$suggested[$itemEmail] ?? [],
					$candidate,
					$readableEntities,
				);
			}

			foreach ($suggested as $k => $item)
			{
				self::prepareCommunicationView($item, $readableEntities);
				$suggested[$k] = $item;
			}
		}

		foreach (array('REPLY_TO', 'REPLY_ALL', 'REPLY_CC') as $field)
		{
			foreach ($activity[$field] as $k => $item)
			{
				if (is_array($item))
					continue;

				$activity[$field][$k] = array_key_exists($item, $suggested)
					? $suggested[$item]
					: array(
						'TYPE'  => 'EMAIL',
						'VALUE' => $item,
					);
			}
		}

		if ($isActivityIncoming && !empty($suggested))
		{
			foreach (array('ITEM_TO', 'ITEM_CC', 'ITEM_BCC') as $field)
			{
				foreach ($activity[$field] as $k => $item)
				{
					$email = mb_strtolower(trim($item['TITLE'] ?? ''));
					if (
						$email === mb_strtolower(trim($activityEmailMeta['__email'] ?? ''))
						|| !array_key_exists($email, $suggested)
					)
					{
						continue;
					}

					$activity[$field][$k] = self::prepareRecipientView($suggested[$email], $readableEntities);
				}
			}
		}

		$activity['REPLY_TO']  = array_values($activity['REPLY_TO']);
		$activity['REPLY_ALL'] = array_values($activity['REPLY_ALL']);
		$activity['REPLY_CC']  = array_values($activity['REPLY_CC']);
	}

	private static function prepareRecipientView(array $item, array $readableEntities): array
	{
		$itemView = array(
			'IMAGE' => $item['IMAGE_URL'] ?? '',
			'TITLE' => $item['VALUE'] ?? $item['TITLE'] ?? '',
		);

		$url = $item['VIEW_URL'] ?? '';
		if ($url === '')
		{
			$url = self::getEntityViewUrl($item, $readableEntities);
		}

		if ($url !== '' && self::hasEntityViewUrl($item, $readableEntities))
		{
			$itemView['URL'] = $url;
		}

		return $itemView;
	}

	private static function getEntityViewUrl(array $item, array $readableEntities): string
	{
		if (!self::hasEntityViewUrl($item, $readableEntities))
		{
			return '';
		}

		return \CCrmOwnerType::GetEntityShowPath(
			(int)$item['ENTITY_TYPE_ID'],
			(int)$item['ENTITY_ID']
		);
	}

	private static function hasEntityViewUrl(array $item, array $readableEntities): bool
	{
		return $readableEntities[(int)($item['ENTITY_TYPE_ID'] ?? 0)][(int)($item['ENTITY_ID'] ?? 0)] ?? false;
	}

	private static function loadReadableEntities(array $items, array $readableEntities = []): array
	{
		$entityTables = [
			\CCrmOwnerType::Contact => \Bitrix\Crm\ContactTable::class,
			\CCrmOwnerType::Company => \Bitrix\Crm\CompanyTable::class,
			\CCrmOwnerType::Lead => \Bitrix\Crm\LeadTable::class,
		];
		$idsByType = [];
		foreach ($items as $item)
		{
			$entityTypeId = (int)($item['ENTITY_TYPE_ID'] ?? 0);
			$entityId = (int)($item['ENTITY_ID'] ?? 0);
			if (
				$entityId > 0
				&& isset($entityTables[$entityTypeId])
				&& !isset($readableEntities[$entityTypeId][$entityId])
			)
			{
				$idsByType[$entityTypeId][] = $entityId;
				$readableEntities[$entityTypeId][$entityId] = false;
			}
		}

		$itemPermissions = \Bitrix\Crm\Service\Container::getInstance()->getUserPermissions()->item();
		foreach ($idsByType as $entityTypeId => $ids)
		{
			$existingIds = [];
			$rows = $entityTables[$entityTypeId]::query()->setSelect(['ID'])->whereIn('ID', $ids)->exec();
			while ($row = $rows->fetch())
			{
				$existingIds[] = (int)$row['ID'];
			}
			if ($existingIds === [])
			{
				continue;
			}

			$itemPermissions->preloadPermissionAttributes($entityTypeId, $existingIds);
			foreach ($existingIds as $entityId)
			{
				$readableEntities[$entityTypeId][$entityId] = $itemPermissions->canRead($entityTypeId, $entityId);
			}
		}

		return $readableEntities;
	}

	private static function selectPreferredCommunication(array $current, array $candidate, array $readableEntities): array
	{
		$typesPriority = [
			\CCrmOwnerType::Contact => 0,
			\CCrmOwnerType::Company => 1,
			\CCrmOwnerType::Lead => 2,
		];
		if (
			$current === []
			|| (
				self::hasEntityViewUrl($candidate, $readableEntities)
				&& (
					!self::hasEntityViewUrl($current, $readableEntities)
					|| $typesPriority[$candidate['ENTITY_TYPE_ID']] < $typesPriority[$current['ENTITY_TYPE_ID']]
				)
			)
		)
		{
			return $candidate;
		}

		return $current;
	}

	public static function prepareCommunication(&$item)
	{
		self::prepareCommunicationView($item, self::loadReadableEntities([$item]));
	}

	private static function prepareCommunicationView(array &$item, array $readableEntities): void
	{
		\CCrmActivity::prepareCommunicationInfo($item);
		$viewUrl = self::getEntityViewUrl($item, $readableEntities);
		if ($viewUrl !== '')
		{
			$item['VIEW_URL'] = $viewUrl;
		}
		else
		{
			unset($item['VIEW_URL']);
		}

		$entityTypes = [
			'\CCrmContact' => \CCrmOwnerType::Contact,
			'\CCrmCompany' => \CCrmOwnerType::Company,
		];

		if ($entityClass = array_search($item['ENTITY_TYPE_ID'], $entityTypes))
		{
			$entity = $entityClass::getListEx(
				[],
				['ID' => $item['ENTITY_ID']],
				false,
				false,
				['PHOTO', 'LOGO']
			)->fetch();

			if (!$entity)
			{
				return;
			}

			if ($item['ENTITY_TYPE_ID'] && \CCrmOwnerType::isDefined($item['ENTITY_TYPE_ID']))
			{
				$item['ENTITY_TYPE'] = \CCrmOwnerType::resolveName($item['ENTITY_TYPE_ID']);
			}

			if (
				(isset($entity['PHOTO']) && $entity['PHOTO'] > 0)
				|| (isset($entity['LOGO']) && $entity['LOGO'] > 0)
			)
			{
				$fileInfo = \CFile::resizeImageGet(
					$entity['PHOTO'] ?? $entity['LOGO'],
					['width' => 38, 'height' => 38],
					BX_RESIZE_IMAGE_EXACT
				);

				$item['IMAGE_URL'] = empty($fileInfo['src']) ? '' : $fileInfo['src'];
			}
		}
	}

	public static function prepareMailboxes()
	{
		global $USER;

		static $mailboxes;

		if (is_null($mailboxes))
		{
			\CBitrixComponent::includeComponentClass('bitrix:main.mail.confirm');
			$mailboxes = \MainMailConfirmComponent::prepareMailboxes();

			$lastEmail = \CUserOptions::getOption('crm', 'activity_email_addresser', '');
			if (check_email($lastEmail))
			{
				$inList = false;

				$lastEmail = mb_strtolower(trim($lastEmail));
				foreach ($mailboxes as $k => $item)
				{
					if (empty($item['name']))
						continue;

					if (mb_strtolower(trim(sprintf('%s <%s>', $item['name'], $item['email']))) == $lastEmail)
					{
						$inList = $k;
						break;
					}
				}

				if ($inList === false)
				{
					if (preg_match('/.*?[<\[\(](.+?)[>\]\)].*/i', $lastEmail, $matches))
						$lastEmail = $matches[1];

					$lastEmail = mb_strtolower(trim($lastEmail));
					foreach ($mailboxes as $k => $item)
					{
						if (mb_strtolower($item['email']) == $lastEmail)
						{
							$inList = $k;
							break;
						}
					}
				}

				if ($inList !== false)
					array_unshift($mailboxes, reset(array_splice($mailboxes, $k, 1)));
			}
		}

		return $mailboxes;
	}

	public static function getCrmCalendarSharingLink(int $entityId, int $entityTypeId): string
	{
		if (!\Bitrix\Main\Loader::includeModule('calendar'))
		{
			return '';
		}

		if ($entityTypeId !== \CCrmOwnerType::Deal)
		{
			$sharing = new \Bitrix\Calendar\Sharing\Sharing(\Bitrix\Main\Engine\CurrentUser::get()->getId());
			return $sharing->getActiveLinkShortUrl() ?? '';
		}

		$deal = \Bitrix\Crm\Service\Container::getInstance()
			->getEntityBroker($entityTypeId)
			->getById($entityId);

		if (!$deal)
		{
			return '';
		}
		$ownerId = $deal->getAssignedById();
		/** @var Link\CrmDealLink $crmDealLink  */
		$crmDealLink = (new \Bitrix\Calendar\Sharing\Link\Factory())->getCrmDealLink($entityId, $ownerId);
		if ($crmDealLink === null)
		{
			$crmDealLink = (new \Bitrix\Calendar\Sharing\Link\Factory())->createCrmDealLink($ownerId, $entityId);
		}

		return \Bitrix\Calendar\Sharing\Helper::getShortUrl($crmDealLink->getUrl());
	}

	private static function prepareCopilotParams(int $userId): array
	{
		if (!Loader::includeModule('mail') || !class_exists('\Bitrix\Mail\Integration\AI\Settings'))
		{
			return [
				'isCopilotEnabled' => false,
			];
		}

		return AI\Settings::instance()->getMailCrmCopilotParams(AI\Settings::MAIL_CRM_NEW_MESSAGE_CONTEXT_ID);
	}
}
