<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Binding;

use Bitrix\Crm\V2\Internal\Access\Binding\AccessPolicy;
use Bitrix\Crm\V2\Internal\Exception\Binding\RuleViolation;
use Bitrix\Crm\V2\Internal\Service\Binding\DeleteHandler;
use Bitrix\Crm\V2\Internal\Service\Binding\FailureFactory;
use Bitrix\Crm\V2\Internal\Service\Binding\MutationBarrier;
use Bitrix\Crm\V2\Internal\Service\Binding\MutationRunner;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\DB\SqlException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Result;

final class DeleteBindingCommand extends AbstractCommand
{
	public function __construct(
		private readonly int $id,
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
			(new MutationRunner($locator->get(MutationBarrier::class)))->run(
				function () use ($locator): void {
					$locator->get(DeleteHandler::class)->handle($this->id, $this->actorUserId);
				},
			);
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
}
