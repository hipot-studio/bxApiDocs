<?php
declare(strict_types=1);

namespace Bitrix\Landing\Copilot;

use Bitrix\AI;
use Bitrix\AI\Engine\IEngine;
use Bitrix\Landing\Agent;
use Bitrix\Landing\Copilot\Generation\Error;
use Bitrix\Landing\Copilot\Generation\Request;
use Bitrix\Landing\Copilot\Generation\Type\Errors;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\EventResult;
use Bitrix\Main\Event;
use Bitrix\Main\Web\Json;
use Bitrix\Main;

/**
 * Handle external events
 */
class EventHandler
{
	public static function onQueueJobExecute(Event $event): EventResult
	{
		/**
		 * @var AI\Result $result
		 */
		$result = $event->getParameter('result');
		if (!$result instanceof AI\Result)
		{
			return new EventResult(EventResult::SUCCESS);
		}

		$engine = $event->getParameter('engine');
		if (!$engine instanceof IEngine)
		{
			return new EventResult(EventResult::SUCCESS);
		}

		$hash = $event->getParameter('queue');
		$request = Request::getByHash($hash);
		if (!$request)
		{
			return new EventResult(EventResult::SUCCESS);
		}

		$error = null;

		$jsonData = $result->getPrettifiedData();
		if (!$jsonData)
		{
			$error = Error::createError(Errors::requestEmpty);
		}
		else
		{
			try
			{
				$data = Json::decode(Converter\Json::expandJsonString($jsonData));
				if (!$data || isset($data['error']))
				{
					$error = Error::createError(Errors::requestError);
					$error->message .= $data['error'] ? ': ' . $data['error'] : '';
				}
			}
			catch (ArgumentException)
			{
				$error = Error::createError(Errors::requestInvalid);
			}
		}

		if (!isset($data) && !isset($error))
		{
			return new EventResult(EventResult::SUCCESS);
		}

		if (isset($error))
		{
			$request->saveError($error);
		}
		else
		{
			$request->saveResult($data);
		}

		$generation = new Generation();
		$generationId = $request->getGenerationId();
		if ($generation->initById($generationId))
		{
			$generation->execute();
		}

		return new EventResult(EventResult::SUCCESS);
	}

	public static function onQueueJobFail(Event $event): EventResult
	{
		$error = Error::createError(Errors::requestFail);
		/**
		 * @var $errorParam Main\Error
		 */
		$errorParam = $event->getParameter('error');
		if ($errorParam)
		{
			$providerError = Error::fromArray($errorParam->jsonSerialize());
			if ($providerError->isCompanyQuota())
			{
				$error = $providerError;
			}
			else
			{
				$error->message .= ': ' . $errorParam->getCode() . ': ' . $errorParam->getMessage();
			}
		}
		$request = Request::getByHash($event->getParameter('queue'), $error->isCompanyQuota());
		if (!$request)
		{
			return new EventResult(EventResult::SUCCESS);
		}
		if ($error->isCompanyQuota())
		{
			self::acceptCompanyQuotaRefusal($request, $error);

			return new EventResult(EventResult::SUCCESS);
		}

		if ($request->getResult() === null)
		{
			$request->saveError($error);
		}

		$generation = new Generation();
		$generationId = $request->getGenerationId();
		if ($generation->initById($generationId))
		{
			$generation->execute();
		}

		return new EventResult(EventResult::SUCCESS);
	}

	private static function acceptCompanyQuotaRefusal(Request $request, Error $error): void
	{
		$generationId = $request->getGenerationId();
		$descriptor = Generation::findDescriptorById($generationId);
		if ($descriptor === null || $descriptor->isFinished || $descriptor->hasError || $request->getResult() !== null)
		{
			return;
		}

		// Keep the refusal independently of the request write and of the busy execution lock.
		$params = [$generationId, base64_encode(Json::encode($error->toArray()))];
		$agentScheduled = false;
		try
		{
			$agentScheduled = Generation::whileUnfinished(
				$generationId,
				static fn () => Agent::addUniqueAgent('executeGeneration', $params, 60, 10),
			);
			if (!$agentScheduled)
			{
				return;
			}
		}
		catch (\Throwable)
		{
			// The request and the generation can still record the refusal.
		}
		try
		{
			Generation::whileUnfinished($generationId, static fn () => $request->saveError($error));
		}
		catch (\Throwable)
		{
			// Recovery below persists the known refusal even when the request cannot be updated.
		}

		$generation = new Generation();
		if (
			$generation->initById($generationId)
			&& $generation->recoverCompanyQuotaRefusal($error->toArray())
			&& $agentScheduled
		)
		{
			Agent::deleteUniqueAgent('executeGeneration', $params);
		}
	}

	/**
	 * A Marta AiNode answer (the markup repair node): the request uuid plays the
	 * role of the queue hash. Answers of foreign node consumers find no request
	 * here and pass through.
	 */
	public static function onAiNodeQueueSuccess(Event $event): EventResult
	{
		$data = $event->getParameter('data');
		$request = self::getNodeRequest($data);
		if (!$request)
		{
			return new EventResult(EventResult::SUCCESS);
		}

		$output = $data['output'] ?? null;
		try
		{
			// The callback's proactive filter rewrites HTML tags in the parsed output.
			if (is_string($data['rawOutputJson'] ?? null))
			{
				$output = Json::decode($data['rawOutputJson']);
			}
			if (is_string($output))
			{
				$output = Json::decode(Converter\Json::expandJsonString($output));
			}
		}
		catch (ArgumentException)
		{
			$output = null;
		}

		if (is_array($output))
		{
			$request->saveResult(['output' => $output]);
		}
		else
		{
			$request->saveError(Error::createError(Errors::requestInvalid));
		}

		self::resumeGeneration($request);

		return new EventResult(EventResult::SUCCESS);
	}

	public static function onAiNodeQueueError(Event $event): EventResult
	{
		$data = $event->getParameter('data');
		$request = self::getNodeRequest($data);
		if (!$request)
		{
			return new EventResult(EventResult::SUCCESS);
		}
		$rawData = $event->getParameter('rawData');
		// Marta emits this code only for a signed landing_markup_repair node with a Sites billing feature.
		// Its refusal describes the request already sent, even if portal billing has changed since.
		$refusal = ($rawData['errorCode'] ?? null) === 'provider_access_refused'
			&& Main\Loader::includeModule('ai') && class_exists(AI\Service\RequestContext\AccessRefusal::class)
			? AI\Service\RequestContext\AccessRefusal::fromErrorPayload($rawData['providerError'] ?? null)
			: null
		;
		if ($refusal?->isQuota() && !$refusal->isUserLimit())
		{
			$error = self::getRepairCompanyQuotaError((string)($data['errorMessage'] ?? ''));
			self::acceptCompanyQuotaRefusal($request, $error);

			return new EventResult(EventResult::SUCCESS);
		}

		if (!$request->isReceived() && !$request->isApplied())
		{
			if ($refusal?->isQuota())
			{
				$error = Error::createError(Errors::personalQuotaExceeded);
				$error->customData = ['scope' => $refusal->scope, 'reason' => $refusal->reason];
				if (!$request->saveError($error))
				{
					throw new \RuntimeException('Could not persist the personal quota refusal for markup repair.');
				}
			}
			else
			{
				$error = Error::createError(Errors::requestFail);
				$message = (string)($data['errorMessage'] ?? '');
				if ($message !== '')
				{
					$error->message .= ': ' . $message;
				}
				$request->saveError($error);
			}
		}

		self::resumeGeneration($request);

		return new EventResult(EventResult::SUCCESS);
	}

	private static function getRepairCompanyQuotaError(string $message): Error
	{
		$details = null;
		$url = '';
		if (Main\Loader::includeModule('vibecodeconnector'))
		{
			$provider = \Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsDetailsProvider::class;
			if (method_exists($provider, 'forCompany'))
			{
				$details = Main\DI\ServiceLocator::getInstance()->get($provider)->forCompany();
			}
			$urlProvider = \Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsUrlProvider::class;
			if (method_exists($urlProvider, 'getCompanyUrl'))
			{
				$url = (new $urlProvider())->getCompanyUrl();
			}
		}

		$error = AI\Public\Dto\CompanyQuotaError::fromConfirmedQuota(
			new Main\Error($message),
			true,
			$url,
			$details?->type,
			$details,
		);

		return Error::fromArray($error->jsonSerialize());
	}

	private static function getNodeRequest(mixed $data): ?Request
	{
		$uuid = is_array($data) ? (string)($data['uuid'] ?? '') : '';

		return $uuid !== '' ? Request::getByHash($uuid) : null;
	}

	private static function resumeGeneration(Request $request): void
	{
		$generation = new Generation();
		if ($generation->initById($request->getGenerationId()))
		{
			$generation->execute();
		}
	}
}
