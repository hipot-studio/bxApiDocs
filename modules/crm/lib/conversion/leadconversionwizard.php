<?php

namespace Bitrix\Crm\Conversion;

use Bitrix\Crm\Integration\Analytics\ConvertEventsContainer;
use Bitrix\Crm\Integration\Analytics\Dictionary;
use Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskCopyFromFields;
use Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskCopyIntent;
use Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskCopyPlan;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Merger\EntityMerger;
use Bitrix\Crm\Service\Container;
use RuntimeException;

class LeadConversionWizard extends EntityConversionWizard
{
	private ?ConvertEventsContainer $convertEventsContainer = null;
	private ?DiskCopyPlan $preparedDiskCopy = null;

	public function isNewApi(): bool
	{
		//lead doesn't support factories yet
		return false;
	}

	/**
	 * @param int $entityID Entity ID.
	 * @param LeadConversionConfig|null $config Configuration parameters.
	 */
	public function __construct($entityID = 0, EntityConversionConfig $config = null, ?ConvertEventsContainer $convertEventsContainer = null)
	{
		$this->convertEventsContainer = $convertEventsContainer;
		$converter = new LeadConverter($config, $this->convertEventsContainer);
		$converter->setEntityID($entityID);

		parent::__construct($converter);
	}

	public function __destruct()
	{
		$this->discardPreparedDiskCopy();
	}
	/**
	 * Check if completion of lead activities is enabled.
	 * Completion of activities is performed then lead goes into final status. It is enabled by default.
	 * @return bool
	 */
	public function isActivityCompletionEnabled()
	{
		/** @var LeadConverter $converter */
		$converter = $this->converter;
		return $converter->isActivityCompletionEnabled();
	}
	/**
	 * Enable/disable completion of lead activities.
	 * Completion of activities is performed then lead goes into final status.
	 * @param bool $enable Flag of enabling completion of lead activities.
	 */
	public function enableActivityCompletion($enable)
	{
		/** @var LeadConverter $converter */
		$converter = $this->converter;
		$converter->enableActivityCompletion($enable);
	}
	/**
	 * Execute wizard.
	 * @param array|null $contextData Conversion context data.
	 * @return bool
	 */
	public function execute(array $contextData = null)
	{
		if ($this->isNewApi())
		{
			return parent::execute($contextData);
		}

		/** @var LeadConverter $converter */
		$converter = $this->converter;

		if(is_array($contextData) && !empty($contextData))
		{
			$converter->setContextData(array_merge($converter->getContextData(), $contextData));
		}

		$result = false;
		try
		{
			$converter->initialize();
			do
			{
				$converter->executePhase();
				$this->convertEventsContainer?->addEvent($converter->getAnalytics());
			}
			while($converter->moveToNextPhase());

			$resultData = $converter->getResultData();
			if($this->isRedirectToShowEnabled())
			{
				$this->redirectUrl = (string)$this->getRedirectUrlByResultData($resultData);

				$this->eventParams = array(
					'name' => 'onCrmEntityConvert',
					'args' => array(
						'entityTypeId' => \CCrmOwnerType::Lead,
						'entityTypeName' => \CCrmOwnerType::LeadName,
						'entityId' => $this->getEntityID()
					)
				);
			}
			$result = true;
		}
		catch(EntityConversionException $e)
		{
			$this->converter?->log(
				'EntityConversionException',
				[
					'type' => get_class($e),
					'exceptionData' => $e->externalize(),
					'extMessage' => $e->getExtendedMessage(),
				],
				\Psr\Log\LogLevel::ERROR
			);
			$this->exception = $e;

			$uri = $this->getRedirectUrlByConversionException($e)?->addParams([
				'lead_id' => $converter->getEntityID(),
				'entityTypeId' => $e->getDestinationEntityTypeID(),
			]);

			$this->redirectUrl = (string)$uri;

			$this->convertEventsContainer?->addEvent($converter->getAnalytics());
		}
		catch(\Exception $e)
		{
			$this->errorText = $e->getMessage();

			$this->convertEventsContainer?->addEvent($converter->getAnalytics());
		}

		if ($this->convertEventsContainer && ($this->errorText || $this->exception))
		{
			$this->convertEventsContainer->setErrorStatus();
		}

		$this->save();
		return $result;
	}

	public function undo()
	{
		$this->converter->undo();
	}

	/**
	 * Prepare entity fields for edit.
	 * @param int $entityTypeID Entity type ID.
	 * @param array &$fields Entity fields.
	 * @param bool|true $encode Encode fields flag.
	 * @return void
	 */
	public function prepareDataForEdit($entityTypeID, array &$fields, $encode = true)
	{
		/** @var LeadConverter $converter */
		$converter = $this->converter;
		$userFields = LeadConversionMapper::getUserFields($entityTypeID);
		$mappedFields = $converter->mapEntityFields($entityTypeID, array('ENABLE_FILES' => false));
		foreach($mappedFields as $k => $v)
		{
			if($k === 'FM' || $k === 'PRODUCT_ROWS')
			{
				$fields[$k] = $v;
				continue;
			}
			elseif(mb_strpos($k, 'UF_CRM') === 0)
			{
				$userField = isset($userFields[$k]) ? $userFields[$k] : null;
				if(is_array($userField))
				{
					// hack for UF
					if($userField['USER_TYPE_ID'] === 'file')
					{
						$GLOBALS["{$k}_old_id"] = $v;
					}
					elseif(!isset($GLOBALS[$k]))
					{
						$GLOBALS[$k] = $_REQUEST[$k] = $v;
					}
				}
			}
			elseif($encode)
			{
				$fields["~{$k}"] = $v;
				if(!is_array($v))
				{
					$fields[$k] = htmlspecialcharsbx($v);
				}
			}
			else
			{
				$fields[$k] = $v;
			}
		}
	}
	/**
	 * Prepare entity fields for save.
	 * @param int $entityTypeID Entity type ID.
	 * @param array &$fields Entity fields.
	 * @return void
	 */
	public function prepareDataForSave($entityTypeID, array &$fields)
	{
		$this->discardPreparedDiskCopy();
		$dstUserFields = LeadConversionMapper::getUserFields($entityTypeID);
		foreach($dstUserFields as $dstName => $dstField)
		{
			if($dstField['USER_TYPE_ID'] === 'file')
			{
				$this->prepareFileUserFieldForSave($dstName, $dstField, $fields);
			}
		}

		/** @var LeadConverter $converter */
		$converter = $this->converter;
		$mappedFields = $converter->mapEntityFields($entityTypeID, array('DISABLE_USER_FIELD_INIT' => true));
		if(!empty($mappedFields))
		{
			$merger = EntityMerger::create($entityTypeID, $converter->getUserID(), true);

			//Skip empty fields if user has left theirs empty.
			$merger->mergeFields(
				$mappedFields,
				$fields,
				true,
				[
					'ENABLE_UPLOAD' => true,
					'SKIP_MULTIPLE_USER_FIELDS' => $this->isSkipMultipleUserFields(),
				]
			);
			$this->prepareDiskCopy((int)$entityTypeID, $fields);
		}
		$this->converter?->log(
			'prepareDataForSave',
				[
					'entityTypeId' => $entityTypeID,
					'fields' => $fields,
				],
			\Psr\Log\LogLevel::DEBUG
		);
	}

	public function runWithPreparedDiskCopy(callable $save): mixed
	{
		$plan = $this->preparedDiskCopy;
		$this->preparedDiskCopy = null;
		if ($plan === null)
		{
			return $save();
		}

		$id = 0;
		try
		{
			$id = DiskCopyIntent::run($plan, $save);

			return $id;
		}
		finally
		{
			if ((int)$id <= 0)
			{
				$plan->cleanup();
			}
		}
	}

	private function discardPreparedDiskCopy(): void
	{
		if ($this->preparedDiskCopy !== null)
		{
			$this->preparedDiskCopy->cleanup();
			$this->preparedDiskCopy = null;
		}
	}

	private function prepareDiskCopy(int $entityTypeId, array &$fields): void
	{
		$sourceFactory = Container::getInstance()->getFactory(\CCrmOwnerType::Lead);
		$targetFactory = Container::getInstance()->getFactory($entityTypeId);
		if ($sourceFactory === null || $targetFactory === null)
		{
			return;
		}
		$source = $sourceFactory->getItem((int)$this->getEntityID());
		if ($source === null)
		{
			throw new RuntimeException('The source lead for rich text conversion no longer exists.');
		}
		$this->preparedDiskCopy = (new DiskCopyFromFields())->prepareForLeadConversion(
			$source, $fields, $targetFactory, $this->converter->getUserID(),
		);
	}
	/**
	 * Load wizard related to entity from session.
	 * @param int $entityID Entity ID.
	 * @return LeadConversionWizard|null
	 */
	public static function load($entityID)
	{
		$storage = self::getSessionLocalStorage(\CCrmOwnerType::Lead);
		if (!$storage)
		{
			return null;
		}

		$externalizedWizardParams = $storage[$entityID] ?? null;
		if (!is_array($externalizedWizardParams))
		{
			return null;
		}

		$item = new LeadConversionWizard($entityID);
		$item->internalize($externalizedWizardParams);
		return $item;
	}

	/**
	 * @inheritDoc
	 */
	public static function remove($entityID)
	{
		if ($entityID > 0)
		{
			static::removeByIdentifier(new ItemIdentifier(\CCrmOwnerType::Lead, (int)$entityID));
		}
	}
}
