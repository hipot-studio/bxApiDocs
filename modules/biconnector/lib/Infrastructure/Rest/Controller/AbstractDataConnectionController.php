<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Controller;

use Bitrix\BIConnector\ExternalSource\Access\SourceAccessGuard;
use Bitrix\BIConnector\Infrastructure\Rest\Access\DataConnectionAccessChecker;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\ResourceReferenceDto;
use Bitrix\BIConnector\Infrastructure\Rest\Exception\DataConnectionRefusal;
use Bitrix\BIConnector\Infrastructure\Rest\Support\DataConnectionResolvedHttpRequest;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\RateLimit\BiToolsRateLimiter;
use Bitrix\BIConnector\Internal\Operation\DataConnection\CallerContext;
use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionAccess;
use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionArgumentContract;
use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionError;
use Bitrix\BIConnector\Internal\Operation\DataConnection\PortalIdentity;
use Bitrix\BIConnector\Superset\ActionFilter\BIConstructorAccess;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Main\Web\Json;
use Bitrix\Rest\APAuth\Auth;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Enum\CallChannel;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\Internal\InternalException;
use Bitrix\Rest\V3\Exception\InvalidJsonException;
use Bitrix\Rest\V3\Exception\RateLimitException;
use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Request\Request;

abstract class AbstractDataConnectionController extends RestController
{
	private ?CallerContext $callerContext = null;
	private ?Action $argumentAction = null;
	private ?Request $argumentRequest = null;
	private array $decodedArguments = [];

	public function getAutoWiredParameters(): array
	{
		$parameters = parent::getAutoWiredParameters();
		foreach ($parameters as $parameter)
		{
			if ($parameter->getClassName() !== Request::class)
			{
				continue;
			}
			$constructor = $parameter->getConstructor();
			$parameter->setConstructor(function (string $className) use ($constructor): Request {
				$this->clearArgumentCapture();
				$source = $this->getRequest();
				try
				{
					$batch = $this->getServer()?->getMethod() === 'batch';
					// MCP passes the arguments only as decoded data; before rest 26.1300.0 the input of the request
					// is the body of the outer MCP call, not the arguments of the tool.
					$mcp = $this->getCallChannel() === CallChannel::Mcp;
					if (!$batch && !$mcp && $source->getJsonList()->getValues() === [] && $source::getInput() !== '')
					{
						try
						{
							$source->decodeJsonStrict();
						}
						catch (SystemException)
						{
							throw new InvalidJsonException();
						}
					}
					$raw = $source->getJsonList()->getValues();
					$prepared = $this->prepareArguments(
						$this->getMethodDescription()?->actionUri ?? '', $raw, $this->getCallerContext()->channel,
					);
					if (!$prepared->isSuccess())
					{
						throw $this->refusal($prepared);
					}
					$this->request = DataConnectionResolvedHttpRequest::fromDecoded(
						$source, $prepared->getData()['arguments'],
					);
					$bound = $constructor($className);
					$this->argumentAction = $this->getCurrentAction();
					$this->argumentRequest = $bound;
					$this->decodedArguments = $raw;

					return $bound;
				}
				catch (\Throwable $throwable)
				{
					$this->clearArgumentCapture();

					throw $throwable;
				}
				finally
				{
					$this->request = $source;
				}
			});
		}

		return $parameters;
	}

	protected function processBeforeAction(Action $action): bool
	{
		$this->clearCallContext();
		$server = $this->getServer();
		if ($server === null)
		{
			throw $this->refusal($this->createAccess()->denied());
		}
		$actorId = (int)$this->getCurrentUser()?->getId();
		$resolved = $this->resolveCallerContext($server, $actorId, $this->getCallChannel());
		if (!$resolved->isSuccess())
		{
			throw $this->refusal($resolved);
		}
		$caller = $resolved->getData()['caller'];
		$readiness = $this->createAccess()->checkReadiness($caller);
		if (!$readiness->isSuccess())
		{
			throw $this->refusal($readiness);
		}
		if ($this->getCallChannel() === CallChannel::Mcp)
		{
			$description = $this->getMethodDescription();
			$checker = new DataConnectionAccessChecker($this->createPortalIdentity());
			if ($description === null || !$checker->canAccess($description, $actorId))
			{
				throw $this->refusal($this->createAccess()->denied());
			}
		}
		$limit = (new BiToolsRateLimiter())->consume($caller->userId);
		if (!$limit['allowed'])
		{
			throw $this->refusal((new Result())->setData(['retryAfter' => $limit['retryAfter']])
				->addError(new Error('Request limit exceeded.', DataConnectionError::ERROR_RATE_LIMIT)));
		}
		$this->callerContext = $caller;

		return parent::processBeforeAction($action) === true;
	}

	protected function getActionResponse(Action $action)
	{
		try
		{
			$bound = null;
			foreach ($action->getArguments() as $argument)
			{
				if ($argument instanceof Request)
				{
					$bound = $argument;

					break;
				}
			}
			if ($bound === null || $this->argumentAction !== $action || $this->argumentRequest !== $bound)
			{
				throw new SystemException('Data connection request binding capture is missing.');
			}

			return parent::getActionResponse($action);
		}
		finally
		{
			$this->clearCallContext();
		}
	}

	protected function processAfterAction(Action $action, $result)
	{
		try
		{
			return parent::processAfterAction($action, $result);
		}
		finally
		{
			$this->clearCallContext();
		}
	}

	protected function runProcessingThrowable(\Throwable $throwable): void
	{
		$this->clearCallContext();
		if ($throwable instanceof RequestValidationException)
		{
			$throwable = new DataConnectionRefusal('INVALID_ARGUMENT', fallback: new RequestValidationException([]));
		}
		parent::runProcessingThrowable($throwable);
	}

	protected function getCallerContext(): CallerContext
	{
		return $this->callerContext ?? throw new SystemException('Data connection caller context is missing.');
	}

	protected function createAccess(): DataConnectionAccess
	{
		return new DataConnectionAccess();
	}

	protected function createPortalIdentity(): PortalIdentity
	{
		return new PortalIdentity();
	}

	private function resolveCallerContext(\CRestServer $server, int $actorId, CallChannel $channel): Result
	{
		$denied = $this->createAccess()->denied();
		$portal = $this->createPortalIdentity()->getPortalKey();
		$authType = $server->getAuthType();
		$authData = $server->getAuthData();
		$userId = $authData['user_id'] ?? null;
		if (
			$actorId <= 0 || $portal === null || trim($portal) === ''
			|| (!is_int($userId) && (!is_string($userId) || preg_match('/^[0-9]+$/D', $userId) !== 1))
			|| (int)$userId !== $actorId || ($authData['auth_type'] ?? null) !== $authType
		)
		{
			return $denied;
		}
		$appId = null;
		if ($channel === CallChannel::Mcp)
		{
			if (
				!$server instanceof \CRestApiServer || $authType !== 'mcp'
				|| (int)($server->getAuth()['user_id'] ?? 0) !== $actorId
			)
			{
				return $denied;
			}
			$identity = (string)$actorId;
		}
		elseif ($authType === \Bitrix\Rest\OAuth\Auth::AUTH_TYPE)
		{
			$identity = $server->getClientId();
			$authenticated = $authData['client_id'] ?? null;
			if (
				$identity === null || trim($identity) === ''
				|| (!is_string($authenticated) && !is_int($authenticated))
				|| !hash_equals($identity, (string)$authenticated)
			)
			{
				return $denied;
			}
			$appId = $identity;
		}
		elseif ($authType === Auth::AUTH_TYPE)
		{
			$authenticated = $authData['password_id'] ?? null;
			$identity = $server->getPasswordId();
			if (($identity === null || $identity === '') && $server instanceof \CRestServerBatchItem)
			{
				$identity = is_int($authenticated) || is_string($authenticated) ? (string)$authenticated : '';
			}
			if (
				$identity === null || preg_match('/^[1-9][0-9]*$/D', $identity) !== 1
				|| (!is_int($authenticated) && !is_string($authenticated))
				|| !hash_equals($identity, (string)$authenticated)
			)
			{
				return $denied;
			}
		}
		else
		{
			return $denied;
		}

		return (new Result())->setData(['caller' => new CallerContext(
			$actorId, $portal, hash('sha256', $authType . ':' . $identity), $appId,
			$channel === CallChannel::Mcp ? 'mcp' : 'rest', CallerContext::newCorrelationId(),
		)]);
	}

	private function prepareArguments(string $uri, array $raw, string $channel): Result
	{
		$result = DataConnectionArgumentContract::validate($uri, $raw, $channel);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return $result->setData(['arguments' => DataConnectionArgumentContract::normalize($uri, $raw)]);
	}

	protected function resourceReferenceDto(array $reference): ResourceReferenceDto
	{
		$dto = new ResourceReferenceDto();
		$dto->kind = $reference['kind'];
		foreach (['sourceId', 'datasetId', 'fileReference', 'csv'] as $name)
		{
			if (array_key_exists($name, $reference))
			{
				$dto->$name = $reference[$name];
			}
		}

		return $dto;
	}

	/**
	 * MCP gives the agent only the error message, so the data that REST returns beside it is added to the message.
	 */
	protected function buildErrorFromException(\Exception $e)
	{
		$error = parent::buildErrorFromException($e);
		if (
			!$e instanceof DataConnectionRefusal
			|| !$error instanceof Error
			|| $this->getCallChannel() !== CallChannel::Mcp
		)
		{
			return $error;
		}
		$data = $e->output($this->getResponseLanguage())['data'] ?? [];
		if ($data === [])
		{
			return $error;
		}

		return new Error(
			rtrim($error->getMessage()) . ' data: ' . Json::encode($data),
			$error->getCode(),
			$error->getCustomData(),
		);
	}

	protected function refusal(Result $result): RestException
	{
		$created = $result->getData()['createdDatasetIds'] ?? null;
		if (is_array($created) && $created !== [] && array_filter($created, 'is_int') === $created)
		{
			$refusal = $this->refusal((new Result())->addErrors($result->getErrors()));
			$correlationId = $result->getData()['correlationId'] ?? null;

			return $refusal instanceof DataConnectionRefusal
				? $refusal->withCreatedDatasetIds($created, is_string($correlationId)
					&& preg_match('/^[a-f0-9]{32}$/D', $correlationId) === 1 ? $correlationId : null)
				: $refusal;
		}
		$error = $result->getErrors()[0] ?? null;
		$code = (string)$error?->getCode();
		if ($code === DataConnectionError::ERROR_RATE_LIMIT)
		{
			$retryAfter = $result->getData()['retryAfter'] ?? null;

			return new DataConnectionRefusal($code, fallback: new RateLimitException(),
				retryAfter: is_int($retryAfter) && $retryAfter > 0 ? $retryAfter : null,
				status: \CRestServer::STATUS_TO_MANY_REQUESTS);
		}
		if ($code === DataConnectionError::ERROR_UNAVAILABLE)
		{
			$correlationId = $result->getData()['correlationId'] ?? null;

			return new DataConnectionRefusal($code,
				correlationId: is_string($correlationId) && preg_match('/^[a-f0-9]{32}$/D', $correlationId) === 1
					? $correlationId : null);
		}
		if ($code === DataConnectionError::ERROR_BUSY)
		{
			return new DataConnectionRefusal($code, status: \CRestServer::STATUS_CONFLICT);
		}
		if (in_array($code, [DataConnectionError::ERROR_INVALID_ARGUMENT, DataConnectionError::ERROR_CONFLICT], true))
		{
			return new DataConnectionRefusal($code, fallback: new RequestValidationException([]),
				status: $code === DataConnectionError::ERROR_CONFLICT
					? \CRestServer::STATUS_CONFLICT : \CRestServer::STATUS_WRONG_REQUEST);
		}
		if (in_array($code, ['INVALID_ARGUMENT', BIConstructorAccess::ERROR_ACCESS_DENIED,
			BIConstructorAccess::ERROR_INSUFFICIENT_TARIFF, BIConstructorAccess::ERROR_TOOL_DISABLED,
			'allowed_only_intranet_user', SourceAccessGuard::ERROR_SOURCE_ACCESS_DENIED], true))
		{
			return new DataConnectionRefusal($code,
				safeError: $error instanceof UserFacingError ? $error : null,
				fallback: $code === 'INVALID_ARGUMENT' ? new RequestValidationException([]) : new AccessDeniedException(),
				status: $code === 'INVALID_ARGUMENT' ? \CRestServer::STATUS_WRONG_REQUEST : \CRestServer::STATUS_FORBIDDEN);
		}
		if ($error instanceof UserFacingError)
		{
			if (in_array($code, ['NAME_EXISTS', 'DATASET_ALREADY_EXIST', 'TABLE_NAME_RESERVED'], true))
			{
				return new DataConnectionRefusal($code, safeError: $error, fallback: new RequestValidationException([]),
					status: \CRestServer::STATUS_CONFLICT);
			}
			if (in_array($code, ['TABLE_ACCESS_DENIED', SourceAccessGuard::ERROR_EXTERNAL_DATA_ADD_DENIED], true))
			{
				return new DataConnectionRefusal($code, safeError: $error, fallback: new AccessDeniedException(),
					status: \CRestServer::STATUS_FORBIDDEN);
			}

			return new DataConnectionRefusal($code, safeError: $error, fallback: new RequestValidationException([]),
				status: \CRestServer::STATUS_WRONG_REQUEST);
		}

		return new InternalException(new SystemException('Unknown data connection refusal.'));
	}

	private function clearArgumentCapture(): void
	{
		$this->argumentAction = null;
		$this->argumentRequest = null;
		$this->decodedArguments = [];
	}

	private function clearCallContext(): void
	{
		$this->callerContext = null;
		$this->clearArgumentCapture();
	}
}
