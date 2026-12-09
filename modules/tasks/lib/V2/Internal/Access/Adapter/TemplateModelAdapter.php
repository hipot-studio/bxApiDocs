<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Access\Adapter;

use Bitrix\Main\Access\AccessibleItem;
use Bitrix\Tasks\Access\Model;
use Bitrix\Tasks\V2\Internal\Entity;

class TemplateModelAdapter implements EntityModelAdapterInterface
{
	public function __construct(
		private readonly Entity\EntityInterface $entity
	)
	{

	}

	/**
	 * The stored template is named by $current, and only its id is taken from it. A caller that already
	 * knows the id passes it to {@see transformOver()} instead; without $current the fields describe a
	 * creation, so the id the request carries selects nothing.
	 */
	public function transform(?Entity\EntityInterface $current = null): ?AccessibleItem
	{
		return $this->transformOver($current instanceof Entity\Template ? (int)$current->getId() : 0);
	}

	/**
	 * The state the operation results in: the fields the request carries patch the stored template
	 * $storedTemplateId, a field left out keeps its stored value. A non-positive id means a creation, which
	 * inherits nothing. Only the identifier is accepted, so no field of a request entity can pass for
	 * stored state.
	 */
	public function transformOver(int $storedTemplateId): ?AccessibleItem
	{
		if (!$this->entity instanceof Entity\Template)
		{
			return null;
		}

		$data = [];

		if ($this->entity->group !== null)
		{
			$data['GROUP_ID'] = (int)$this->entity->group->getId();
		}

		if ($this->entity->replicate !== null)
		{
			$data['REPLICATE'] = $this->entity->replicate;
		}

		if ($this->entity->creator !== null)
		{
			$data['CREATED_BY'] = $this->entity->creator->getId();
		}

		if ($this->entity->responsibleCollection !== null)
		{
			$data['RESPONSIBLES'] = $this->entity->responsibleCollection->getIds();
		}

		if ($this->entity->accomplices !== null)
		{
			$data['ACCOMPLICES'] = $this->entity->accomplices->getIds();
		}

		if ($this->entity->auditors !== null)
		{
			$data['AUDITORS'] = $this->entity->auditors->getIds();
		}

		if ($this->entity->base?->id !== null)
		{
			$data['BASE_TEMPLATE_ID'] = (int)$this->entity->base->id;
		}

		if ($this->entity->parent?->getId() !== null)
		{
			$data['PARENT_ID'] = (int)$this->entity->parent->getId();
		}

		if ($this->entity->task?->id !== null)
		{
			$data['TASK_ID'] = (int)$this->entity->task->id;
		}

		return Model\TemplateModel::createFromArray($data, $this->getStoredModel($storedTemplateId));
	}

	public function create(): AccessibleItem
	{
		return Model\TemplateModel::createFromId($this->entity->getId());
	}

	private function getStoredModel(int $storedTemplateId): ?Model\TemplateModel
	{
		if ($storedTemplateId <= 0)
		{
			return null;
		}

		$model = Model\TemplateModel::createFromId($storedTemplateId);

		return $model instanceof Model\TemplateModel ? $model : null;
	}
}
