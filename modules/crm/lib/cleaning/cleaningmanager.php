<?php
namespace Bitrix\Crm\Cleaning;

use Bitrix\Crm\Agent\Routine\CleaningAgent;
use Bitrix\Crm\Cleaning\Cleaner\Options;
use Bitrix\Crm\EntityAddress;
use Bitrix\Crm\EntityAddressType;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\V2\Internal\Service\Item\Binding\PrimaryContactRestorer;
use Bitrix\Crm\V2\Internal\Service\Item\Binding\PrimaryContactTransactionException;
use Bitrix\Main;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\Result;
use Bitrix\Crm\Integration\Catalog\Contractor;

class CleaningManager
{
	public const PRIMARY_CONTACT_CLEANUP_FAILED = 'CRM_PRIMARY_CONTACT_CLEANUP_FAILED';
	public static function register($entityTypeID, $entityID, ?int $forceUserId = null): void
	{
		if(!CleaningAgent::isActive())
		{
			CleaningAgent::activate();
		}

		[$entityTypeID, $entityID] = static::normalizeIds($entityTypeID, $entityID);

		$upsertData = [
			'ENTITY_TYPE_ID' => $entityTypeID,
			'ENTITY_ID' => $entityID,
		];

		if ($forceUserId !== null)
		{
			$upsertData['FORCE_USER_ID'] = $forceUserId;
		}

		Entity\CleaningTable::upsert($upsertData);
	}

	public static function unregister($entityTypeID, $entityID)
	{
		[$entityTypeID, $entityID] = static::normalizeIds($entityTypeID, $entityID);

		Entity\CleaningTable::delete(['ENTITY_TYPE_ID' => $entityTypeID, 'ENTITY_ID' => $entityID]);
	}

	private static function normalizeIds($entityTypeID, $entityID): array
	{
		$entityTypeID = (int)$entityTypeID;
		$entityID = (int)$entityID;

		if ($entityTypeID <= 0)
		{
			throw new Main\ArgumentOutOfRangeException('entityTypeID', 1);
		}

		if ($entityID <= 0)
		{
			throw new Main\ArgumentOutOfRangeException('entityID', 1);
		}

		return [$entityTypeID, $entityID];
	}

	public static function getQueuedItems($limit = 10)
	{
		$limit = (int)$limit;

		if($limit <= 0)
		{
			$limit = 10;
		}

		$dbResult = Entity\CleaningTable::getList(
			[
				'select' => ['ENTITY_TYPE_ID', 'ENTITY_ID', 'FORCE_USER_ID'],
				'order' => ['CREATED_TIME' => 'ASC'],
				'limit' => $limit
			]
		);

		$items = [];
		while($fields = $dbResult->Fetch())
		{
			$items[] = $fields;
		}

		return $items;
	}

	/**
	 * Removes the links of a deleted contact to its owners: leads, deals, companies, quotes and smart processes.
	 * A part of the cleaning of the contact; is safe to run once more.
	 */
	public static function unbindContactFromOwners(int $contactId, ?Context $flagContext = null): void
	{
		$flagContext ??= Context::getCurrent();
		$restorePrimaryContact = Main\Config\Feature::isEnabled(
			\Bitrix\Crm\Feature\ClientBlockFields::class,
			$flagContext,
		);
		PrimaryContactRestorer::forRemovedContact(
			$contactId,
			$flagContext,
			static function() use ($contactId, $restorePrimaryContact): void {
				$updateOwnerField = !$restorePrimaryContact;
				\Bitrix\Crm\Binding\LeadContactTable::unbindAllLeads($contactId, $updateOwnerField);
				\Bitrix\Crm\Binding\DealContactTable::unbindAllDeals($contactId, $updateOwnerField);
				\Bitrix\Crm\Binding\ContactCompanyTable::unbindAllCompanies($contactId);
				\Bitrix\Crm\Binding\QuoteContactTable::unbindAllQuotes($contactId, $updateOwnerField);
				\Bitrix\Crm\Binding\EntityContactTable::deleteByContact($contactId);
			},
			static function() use ($contactId): void {
				\Bitrix\Crm\Binding\LeadContactTable::unbindAllLeads($contactId, true, false);
				\Bitrix\Crm\Binding\DealContactTable::unbindAllDeals($contactId, true, false);
				\Bitrix\Crm\Binding\QuoteContactTable::unbindAllQuotes($contactId, true, false);
			},
		);
	}

	public static function getCleaner(int $entityTypeId, int $entityId): Cleaner
	{
		$options = new Cleaner\Options($entityTypeId, $entityId);

		$cleaner = new Cleaner($options);

		static::customizeCleaner($cleaner);

		return $cleaner;
	}

	private static function customizeCleaner(Cleaner $cleaner): void
	{
		$entityTypeId = $cleaner->getOptions()->getEntityTypeId();

		if (
			$entityTypeId === \CCrmOwnerType::Lead
			|| $entityTypeId === \CCrmOwnerType::Contact
			|| $entityTypeId === \CCrmOwnerType::Company
		)
		{
			$cleaner->addJob(
				new class extends Cleaner\Job {
					public function run(Options $options): Result
					{
						EntityAddress::unregister(
							$options->getEntityTypeId(),
							$options->getEntityId(),
							EntityAddressType::Primary,
						);

						return new Result();
					}
				}
			);
		}

		if ($entityTypeId === \CCrmOwnerType::Company)
		{
			$cleaner->addJob(
				new class extends Cleaner\Job {
					public function run(Options $options): Result
					{
						EntityAddress::unregister(
							$options->getEntityTypeId(),
							$options->getEntityId(),
							EntityAddressType::Registered,
						);

						return new Result();
					}
				}
			);
			$cleaner->addJob(
				new class extends Cleaner\Job {
					public function run(Options $options): Result
					{
						$companyId = $options->getEntityId();
						\CCrmContact::ProcessCompanyDeletion($companyId);
						\CCrmDeal::ProcessCompanyDeletion($companyId);
						// one query instead of CCrmLead::ProcessCompanyDeletion, which updates every lead separately;
						// IS_RETURN_CUSTOMER follows Field\IsReturnCustomerForLead: not recalculated on the successful stage
						$container = \Bitrix\Crm\Service\Container::getInstance();
						$connection = Main\Application::getConnection();
						$successfulStageId = $connection->getSqlHelper()->forSql(
							(string)$container->getFactory(\CCrmOwnerType::Lead)?->getSuccessfulStage()?->getStatusId()
						);
						$connection->queryExecute(
							"UPDATE b_crm_lead SET COMPANY_ID = NULL,"
							. " IS_RETURN_CUSTOMER = CASE WHEN STATUS_ID = '{$successfulStageId}' THEN IS_RETURN_CUSTOMER"
							. " WHEN CONTACT_ID > 0 THEN 'Y' ELSE 'N' END"
							. " WHERE COMPANY_ID = {$companyId}"
						);
						$container->getLeadBroker()?->resetAllCache();
						$container->getDealBroker()?->resetAllCache();

						return new Result();
					}
				}
			);
		}

		if ($entityTypeId === \CCrmOwnerType::Contact)
		{
			$cleaner
				->addJob(
					new class extends Cleaner\Job {
						public function run(Options $options): Result
						{
							$flagContext = $options->getEnvironment() === Options::ENVIRONMENT_AGENT
								? new Context($options->getForceUserId())
								: Context::getCurrent();
							try
							{
								CleaningManager::unbindContactFromOwners($options->getEntityId(), $flagContext);
							}
							catch (\Throwable $exception)
							{
								if (
									$options->getEnvironment() !== Options::ENVIRONMENT_AGENT
									|| $exception instanceof PrimaryContactTransactionException
									|| !Main\Config\Feature::isEnabled(
										\Bitrix\Crm\Feature\ClientBlockFields::class,
										$flagContext,
									)
								)
								{
									throw $exception;
								}

								Main\Application::getInstance()->getExceptionHandler()->writeToLog($exception);

								return (new Result())->addError(new Main\Error(
									$exception->getMessage(),
									CleaningManager::PRIMARY_CONTACT_CLEANUP_FAILED,
								));
							}

							return new Result();
						}
					}
				)
			;
		}

		if ($entityTypeId === \CCrmOwnerType::Company || $entityTypeId === \CCrmOwnerType::Contact)
		{
			$cleaner
				->addJob(
					new class extends Cleaner\Job {
						public function run(Options $options): Result
						{
							if (Main\Loader::includeModule('sale'))
							{
								$binding = new \Bitrix\Crm\Order\ContactCompanyBinding($options->getEntityTypeId());
								$binding->unbind($options->getEntityId());
							}

							return new Result();
						}
					}
				)
				->addJob(
					new class extends Cleaner\Job {
						public function run(Options $options): Result
						{
							(new Contractor\StoreDocumentContactCompanyBinding($options->getEntityTypeId()))
								->unbind($options->getEntityId());
							(new Contractor\AgentContractContactCompanyBinding($options->getEntityTypeId()))
								->unbind($options->getEntityId());

							return new Result();
						}
					}
				)
				->addJob(
					new class extends Cleaner\Job {
						public function run(Options $options): Result
						{
							$requisite = new \Bitrix\Crm\EntityRequisite();

							return $requisite->deleteByEntity($options->getEntityTypeId(), $options->getEntityId());
						}
					}
				)
			;
		}

		if ($entityTypeId === \CCrmOwnerType::Deal)
		{
			$cleaner->addJob(
				new class extends Cleaner\Job {
					public function run(Cleaner\Options $options): Result
					{
						\Bitrix\Crm\Binding\DealContactTable::unbindAllContacts($options->getEntityId());

						return new Result();
					}
				}
			);
		}

		if ($entityTypeId === \CCrmOwnerType::Quote)
		{
			$cleaner
				->addJob(
					new class extends Cleaner\Job {
						public function run(Cleaner\Options $options): Result
						{
							\Bitrix\Crm\Binding\QuoteContactTable::unbindAllContacts($options->getEntityId());

							return new Result();
						}
					}
				)
				->addJob(
					new class extends Cleaner\Job {
						public function run(Cleaner\Options $options): Result
						{
							return \Bitrix\Crm\QuoteElementTable::deleteByQuoteId($options->getEntityId());
						}
					}
				)
			;
		}

		if (\CCrmOwnerType::isUseDynamicTypeBasedApproach($entityTypeId))
		{
			$cleaner
				->addJob(
					new class extends Cleaner\Job {
						public function run(Cleaner\Options $options): Result
						{
							\Bitrix\Crm\Binding\EntityContactTable::deleteByItem(
								$options->getEntityTypeId(),
								$options->getEntityId(),
							);

							return new Result();
						}
					}
				)
				->addJob(
					new class extends Cleaner\Job {
						public function run(Cleaner\Options $options): Result
						{
							\Bitrix\Crm\Model\AssignedTable::deleteByItem(
								$options->getEntityTypeId(),
								$options->getEntityId(),
							);

							return new Result();
						}
					}
				)
				->addJob(
					new class extends Cleaner\Job {
						public function run(Cleaner\Options $options): Result
						{
							\Bitrix\Crm\Binding\OrderEntityTable::deleteByOwner(
								$options->getEntityTypeId(),
								$options->getEntityId(),
							);

							return new Result();
						}
					}
				)
			;
		}
	}
}
