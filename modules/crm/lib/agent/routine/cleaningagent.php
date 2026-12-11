<?php
namespace Bitrix\Crm\Agent\Routine;

use Bitrix\Crm;
use Bitrix\Crm\V2\Internal\Service\Item\Binding\PrimaryContactTransactionException;

class CleaningAgent extends Crm\Agent\AgentBase
{
	/** @var bool|null  */
	private static $isActive = null;

	public static function doRun()
	{
		$start = microtime(true);
		//\CCrmUtils::Trace("CleaningAgent: run", ConvertTimeStamp($now, 'FULL'), 1);
		$items = Crm\Cleaning\CleaningManager::getQueuedItems(50);
		if(empty($items))
		{
			return false;
		}

		foreach($items as $item)
		{
			$entityTypeID = (int)$item['ENTITY_TYPE_ID'];
			$entityID = (int)$item['ENTITY_ID'];
			$forceUserId = isset($item['FORCE_USER_ID']) ? (int)$item['FORCE_USER_ID'] : null;
			$retainOnFailure = $entityTypeID === \CCrmOwnerType::Contact
				&& \Bitrix\Main\Config\Feature::isEnabled(
					Crm\Feature\ClientBlockFields::class,
					new \Bitrix\Main\Config\Feature\Context($forceUserId),
				);
			$retain = false;
			$stop = false;

			if (\CCrmOwnerType::isUseFactoryBasedApproach($entityTypeID))
			{
				$cleaner = Crm\Cleaning\CleaningManager::getCleaner($entityTypeID, $entityID);
				$cleaner->getOptions()->setEnvironment(Crm\Cleaning\Cleaner\Options::ENVIRONMENT_AGENT);
				$cleaner->getOptions()->setForceUserId($forceUserId);

				try
				{
					$result = $cleaner->cleanup();
					$retain = $retainOnFailure && $result->getErrorCollection()->getErrorByCode(
						Crm\Cleaning\CleaningManager::PRIMARY_CONTACT_CLEANUP_FAILED,
					) !== null;
				}
				catch (\Throwable $throwable)
				{
					$retain = $retainOnFailure;
					$stop = $retainOnFailure
						&& $throwable instanceof PrimaryContactTransactionException;
					if ($retainOnFailure)
					{
						\Bitrix\Main\Application::getInstance()->getExceptionHandler()->writeToLog($throwable);
					}
				}
			}
			else
			{
				//todo remove this branch after implementing factories for all entity types
				$entity = Crm\Entity\EntityManager::resolveByTypeID($entityTypeID);
				if($entity !== null)
				{
					try
					{
						$entity->cleanup($entityID);
					}
					catch(\Throwable $throwable)
					{
					}
				}
			}

			if (!$retain)
			{
				Crm\Cleaning\CleaningManager::unregister($entityTypeID, $entityID);
			}
			$end = microtime(true);

			if(($end - $start) >= 1.0 || $stop)
			{
				break;
			}
		}
		return true;
	}

	public static function isActive()
	{
		if(self::$isActive === null)
		{
			$dbResult = \CAgent::GetList(array('ID' => 'DESC'), array('NAME' => __CLASS__.'::run(%'));
			self::$isActive = is_array($dbResult->Fetch());
		}
		return self::$isActive;
	}

	public static function activate()
	{
		self::$isActive = !!(\CAgent::AddAgent(
			__CLASS__.'::run();',
			'crm',
			'N',
			10,
			'',
			'Y',
			ConvertTimeStamp(time() + \CTimeZone::GetOffset(), 'FULL')
		));
	}
}
