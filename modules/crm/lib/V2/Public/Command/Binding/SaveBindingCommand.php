<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Binding;

use Bitrix\Crm\V2\Internal\Access\Binding\AccessPolicy;
use Bitrix\Crm\V2\Internal\Entity\Binding\Binding as InternalBinding;
use Bitrix\Crm\V2\Internal\Entity\Binding\BindingObject;
use Bitrix\Crm\V2\Internal\Exception\Binding\RuleViolation;
use Bitrix\Crm\V2\Internal\Service\Binding\FailureFactory;
use Bitrix\Crm\V2\Internal\Service\Binding\MutationBarrier;
use Bitrix\Crm\V2\Internal\Service\Binding\MutationRunner;
use Bitrix\Crm\V2\Internal\Service\Binding\SaveHandler;
use Bitrix\Crm\V2\Public\Entity\Binding\Binding;
use Bitrix\Crm\V2\Public\Entity\Binding\Configuration;
use Bitrix\Crm\V2\Public\Entity\Binding\ObjectConfiguration;
use Bitrix\Crm\V2\Public\OwnerType;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\DB\SqlException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Result;

final class SaveBindingCommand extends AbstractCommand
{
	public function __construct(
		private readonly ?int $id,
		private readonly Configuration $configuration,
		private readonly int $actorUserId,
	)
	{
	}

	protected function execute(): Result
	{
		$result = new Result();
		try
		{
			$locator = ServiceLocator::getInstance();
			$locator->get(AccessPolicy::class)->assertManage($this->actorUserId);
			$binding = (new MutationRunner($locator->get(MutationBarrier::class)))->run(
				fn (): Binding => $this->saveBinding($locator),
			);
			$result->setData(['binding' => $binding]);
		}
		catch (RuleViolation $exception)
		{
			$result->addError(FailureFactory::create($exception->getErrorCode(), $exception->getParameters()));
		}
		catch (SqlException|PersistenceException)
		{
			$result->addError(FailureFactory::create('STORAGE_FAILED'));
		}

		return $result;
	}

	private function saveBinding(ServiceLocator $locator): Binding
	{
		$next = new InternalBinding(
			id: $this->id,
			title: $this->configuration->title,
			objects: array_map(static fn (ObjectConfiguration $object, int $index): BindingObject => new BindingObject(
				id: $object->id,
				sourceTypeId: $object->source->getId(),
				title: $object->title,
				code: $object->code,
				multiple: $object->multiple,
				required: $object->required,
				parentCode: $object->parentCode,
				sort: $index,
			), $this->configuration->objects, array_keys($this->configuration->objects)),
			connectedTypes: array_map(static fn (OwnerType $type): int => $type->getId(),
				$this->configuration->connectedTypes),
		);
		$saved = $locator->get(SaveHandler::class)->handle($this->id, $next, $this->actorUserId);

		return new Binding(
			$saved->id,
			new Configuration(
				$saved->title,
				array_map(static fn (BindingObject $object): ObjectConfiguration => new ObjectConfiguration(
					$object->id,
					OwnerType::fromId($object->sourceTypeId),
					$object->title,
					$object->code,
					$object->multiple,
					$object->required,
					$object->parentCode,
				), $saved->objects),
				array_map(OwnerType::fromId(...), $saved->connectedTypes),
			),
			$saved->createdAt,
			$saved->updatedAt,
		);
	}
}
