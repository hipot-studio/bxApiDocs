<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\CustomController\Activity;

use Bitrix\Crm\V2\Infrastructure\Rest\Controller\Availability\ActivityEnabledProvider;
use Bitrix\Crm\V2\Infrastructure\Rest\CustomController\AbstractController;
use Bitrix\Crm\V2\Infrastructure\Rest\Exception\Activity\ActivityBindingNotFoundException;
use Bitrix\Crm\V2\Infrastructure\Rest\Exception\Activity\ActivityCompletedException;
use Bitrix\Crm\V2\Infrastructure\Rest\Exception\Activity\ActivityWithoutBindingsException;
use Bitrix\Crm\V2\Public\Command\Activity\AbstractActivityCommand;
use Bitrix\Crm\V2\Public\Command\Activity\ActivityCommandError;
use Bitrix\Crm\Activity\Provider\RestApp;
use Bitrix\Rest\AppTable;
use Bitrix\Crm\V2\Public\Command\Item\Scope;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Error;
use Bitrix\Main\Request;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\EntityNotFoundException;
use Bitrix\Rest\V3\Exception\MethodNotFoundException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Schema\CheckEnabledProvider;

/**
 * What the REST V3 methods writing an activity share: the gate of the wave they are published with, the run of
 * a command of {@see \Bitrix\Crm\V2\Public\Command\Activity} on behalf of REST and the translation of its refusal.
 *
 * Transport only: the rights, the context and the operation belong to the commands.
 */
abstract class AbstractActivityWriteController extends AbstractController
{
	/** The key of the custom data of an {@see ActivityCommandError::INVALID_FIELD} naming the field. */
	private const INVALID_FIELD_KEY = 'field';

	private CheckEnabledProvider $availability;

	/** @var \Closure(AbstractActivityCommand): Result */
	private \Closure $commandRunner;

	/**
	 * @param CheckEnabledProvider|null $availability whether the methods are published, the flag of the wave by
	 *        default, as for the reading of the activities.
	 * @param (\Closure(AbstractActivityCommand $command): Result)|null $commandRunner runs a command and answers
	 *        its result, which is what it does by default.
	 */
	public function __construct(
		?Request $request = null,
		?CheckEnabledProvider $availability = null,
		?\Closure $commandRunner = null,
	)
	{
		parent::__construct($request);

		$this->availability = $availability ?? new ActivityEnabledProvider();
		$this->commandRunner = $commandRunner
			?? static fn(AbstractActivityCommand $command): Result => $command->run()
		;
	}

	/**
	 * The full name of the method the action is published under, as a client calls it.
	 */
	abstract protected function getMethodName(Action $action): string;

	/**
	 * The REST answer to a failed result of a command or of the provider of the activities. A code the contract
	 * does not know is not a REST exception, so REST answers it as its internal error and keeps the message for
	 * the log.
	 *
	 * The fields that break the rules of their kind of activity are answered together, as one validation error
	 * naming each of them by its REST name.
	 */
	protected static function refusalOf(Result $result, int $id): \Throwable
	{
		$errors = $result->getErrors();
		$fieldErrors = [];
		foreach ($errors as $error)
		{
			if ($error->getCode() === ActivityCommandError::INVALID_FIELD)
			{
				$field = $error->getCustomData()[self::INVALID_FIELD_KEY] ?? '';
				$fieldErrors[] = new Error($error->getMessage(), is_string($field) ? $field : '');
			}
		}
		if ($fieldErrors !== [])
		{
			return new RequestValidationException($fieldErrors);
		}

		foreach ($errors as $error)
		{
			$refusal = match ($error->getCode())
			{
				ActivityCommandError::NOT_FOUND => new EntityNotFoundException($id),
				ActivityCommandError::ACCESS_DENIED,
				ActivityCommandError::PARENT_ACCESS_DENIED => new AccessDeniedException(),
				ActivityCommandError::BINDING_NOT_FOUND => new ActivityBindingNotFoundException(),
				ActivityCommandError::WITHOUT_BINDINGS => new ActivityWithoutBindingsException(),
				ActivityCommandError::COMPLETED => new ActivityCompletedException(),
				default => null,
			};
			if ($refusal !== null)
			{
				return $refusal;
			}
		}

		$message = ($errors[0] ?? null)?->getMessage();

		return new \RuntimeException($message ?? 'The activity command failed without an error.');
	}

	/**
	 * Runs the command in the scope of REST, throws the answer to its refusal and answers its successful result.
	 */
	protected function perform(AbstractActivityCommand $command, int $activityId): Result
	{
		$this->assertApplicationOwnsActivity($activityId);

		$result = ($this->commandRunner)($command->setScope(Scope::Rest));
		if (!$result->isSuccess())
		{
			throw static::refusalOf($result, $activityId);
		}

		return $result;
	}

	private function assertApplicationOwnsActivity(int $activityId): void
	{
		$activity = \CCrmActivity::GetByID($activityId, false);
		if (!is_array($activity) || $activity['PROVIDER_ID'] !== RestApp::getId())
		{
			return;
		}

		$clientId = $this->getServer()?->getClientId();
		$application = $clientId ? AppTable::getByClientId($clientId) : null;
		if (!$application || (int)$activity['ASSOCIATED_ENTITY_ID'] !== (int)$application['ID'])
		{
			throw new EntityNotFoundException($activityId);
		}
	}

	/**
	 * An unpublished method is refused before its request is parsed, with the answer the schema gives to a method
	 * it does not know: the schema of REST is cached, so it may still route a call after the flag is off.
	 */
	protected function processBeforeAction(Action $action): bool
	{
		if (!$this->availability->isEnabled())
		{
			throw new MethodNotFoundException($this->getMethodName($action));
		}

		return parent::processBeforeAction($action) === true;
	}
}
