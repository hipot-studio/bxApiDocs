<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\V2\Internal\Repository\SystemField\AvailabilityRepositoryInterface;
use Bitrix\Crm\V2\Internal\Repository\SystemField\DescriptionRepositoryInterface;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Removes the settings of system fields that lost what they address - a deleted pipeline, a deleted
 * entity type, an addressee that stopped existing. Without it a portal keeps rows nobody can reach
 * through the form, and the identifier of a pipeline is reused: a new pipeline created later would
 * inherit the restrictions of a deleted one.
 *
 * Called from the event of the deletion of the table itself and not from any of the callers: a pipeline
 * is deleted through the interface, through REST, through the sales tunnels, through an AI function,
 * through the import of a configuration, and every one of those reaches its own table. The three tables
 * are the doors, and there are three of them because that is how many tables the deletion ends in:
 * {@see \Bitrix\Crm\Model\ItemCategoryTable::onAfterDelete()} for the pipelines of smart processes and
 * of the newer entities, {@see \Bitrix\Crm\Category\Entity\DealCategoryTable::onAfterDelete()} for the
 * pipelines of deals, and {@see \Bitrix\Crm\Model\Dynamic\TypeTable::onAfterDelete()} for an entity type
 * as a whole.
 *
 * This is the lifecycle event of a table and not the published event of the module: it is a step of the
 * same deletion, next to the rest of what the module purges there, while a subscription to the published
 * one would be a separate operation nobody rolls back. A transaction is not part of the guarantee -
 * neither the deletion of a pipeline nor the deletion of an entity type opens one.
 *
 * The fourth door is different in kind, because an addressee is not ours to watch through a table of
 * ours: an employee and a node of the company structure are gone from other modules, and what CRM has
 * there is the published event of those
 * ({@see \Bitrix\Crm\V2\Infrastructure\EventHandler\SystemField\AddresseeLifecycleHandler}).
 *
 * One class purges every storage of the settings of system fields, because a caller deleting a pipeline
 * has no business knowing how many tables the setting of a field lives in. Today those are the storage
 * of availability and the storage of descriptions, and a storage joining later is one more dependency
 * and one more line in each method.
 *
 * @internal
 */
final class SystemFieldSettingsPurger
{
	private readonly AvailabilityRepositoryInterface $availabilityRepository;
	private readonly AvailabilityService $availabilityService;
	private readonly DescriptionRepositoryInterface $descriptionRepository;
	private readonly DescriptionService $descriptionService;

	public function __construct(
		?AvailabilityRepositoryInterface $availabilityRepository = null,
		?AvailabilityService $availabilityService = null,
		?DescriptionRepositoryInterface $descriptionRepository = null,
		?DescriptionService $descriptionService = null,
	)
	{
		$locator = ServiceLocator::getInstance();
		$this->availabilityRepository = $availabilityRepository
			?? $locator->get(AvailabilityRepositoryInterface::class);
		$this->availabilityService = $availabilityService ?? $locator->get(AvailabilityService::class);
		$this->descriptionRepository = $descriptionRepository
			?? $locator->get(DescriptionRepositoryInterface::class);
		$this->descriptionService = $descriptionService ?? $locator->get(DescriptionService::class);
	}

	/**
	 * Every setting addressed to one pipeline of an entity type. The level "all pipelines" is not
	 * touched: it belongs to the entity type and is what the pipelines that remain inherit.
	 */
	public function purgeCategory(EntityType $entityType, int $categoryId): void
	{
		$this->availabilityRepository->deleteByCategory($entityType, $categoryId);
		$this->descriptionRepository->deleteByCategory($entityType, $categoryId);

		$this->forgetAnswers($entityType);
	}

	/**
	 * Every setting of an entity type, the level "all pipelines" included.
	 */
	public function purgeEntityType(EntityType $entityType): void
	{
		$this->availabilityRepository->deleteByEntityType($entityType);
		$this->descriptionRepository->deleteByEntityType($entityType);

		$this->forgetAnswers($entityType);
	}

	/**
	 * Every rule addressed to an addressee that stopped existing - a dismissed employee, a deleted node
	 * of the company structure. Without it the rule stays, addresses nobody, and the field it guards
	 * disappears for every employee but the administrators of the portal and of CRM - in the pipeline
	 * it was set in and in every pipeline inheriting the level "all pipelines".
	 *
	 * Only the availability is reached: an addressee is what the availability is written in terms of,
	 * while a description addresses a pipeline and a language and has no addressee to lose.
	 *
	 * Unlike a pipeline and an entity type, an addressee belongs to the portal rather than to one entity
	 * type, so the rules go in one query across all of them - and the memory of the whole service goes
	 * with them for the same reason.
	 *
	 * @param string[] $accessCodes
	 */
	public function purgeAccessCodes(array $accessCodes): void
	{
		$this->availabilityRepository->deleteByAccessCodes($accessCodes);

		$this->availabilityService->forgetMemory();
	}

	/**
	 * The shared answers are purged by the model on the delete itself; what the process remembers is
	 * not, and a setting read back after the deletion inside the same request would answer with rows
	 * that are gone.
	 *
	 * Which is why only the memory is dropped here: purging the shared answers a second time would empty
	 * a directory the deletion has just emptied, and the deletion of an entity type reaches this once per
	 * pipeline of it.
	 */
	private function forgetAnswers(EntityType $entityType): void
	{
		$this->availabilityService->forgetMemory($entityType);
		$this->descriptionService->forgetMemory($entityType);
	}
}
