<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Controller\Copy\Template;

use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\Engine\AutoWire\Parameter;
use Bitrix\Tasks\V2\Infrastructure\Controller\BaseController;
use Bitrix\Tasks\V2\Internal\Access\Template\Permission;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Copy\CopySource;
use Bitrix\Tasks\V2\Public\Command\Template\CheckList\SaveCheckListCommand;
use Bitrix\Tasks\V2\Public\Provider\CheckListProvider;

class CheckList extends BaseController
{
	/**
	 * @ajaxAction tasks.V2.Copy.Template.CheckList.copy
	 */
	public function copyAction(
		#[Permission\CheckList\Save]
		Entity\Template $template,
		#[Permission\Read]
		Entity\Template $sourceTemplate,
		int $sourceCheckListId,
		CheckListProvider $checkListProvider,
	): ?Entity\CheckList
	{
		$result = (new SaveCheckListCommand(
			template: $template,
			updatedBy: $this->userId,
			copySource: new CopySource(
				type: Entity\CheckList\Type::Template,
				entityId: (int)$sourceTemplate->getId(),
				checkListId: $sourceCheckListId,
			),
		))->run();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $checkListProvider->getByEntity(
			$template->getId(),
			$this->userId,
			Entity\CheckList\Type::Template,
		);
	}

	/**
	 * The source template is bound by identifier only: member fields coming from the request must not
	 * reach the model the read permission is calculated on, so members are read from the database.
	 */
	protected function getExactParameters(): array
	{
		$parameters = array_values(
			array_filter(
				parent::getExactParameters(),
				static fn (Parameter $parameter): bool => !(
					$parameter instanceof ExactParameter
					&& $parameter->getClassName() === Entity\Template::class
					&& $parameter->getParameterName() === 'sourceTemplate'
				),
			),
		);

		$parameters[] = new ExactParameter(
			Entity\Template::class,
			'sourceTemplate',
			fn (string $className, array $sourceTemplate): ?Entity\EntityInterface => $this->getWithAccess(
				$this,
				'sourceTemplate',
				new Entity\Template(id: (int)($sourceTemplate['id'] ?? 0)),
			),
		);

		return $parameters;
	}
}
