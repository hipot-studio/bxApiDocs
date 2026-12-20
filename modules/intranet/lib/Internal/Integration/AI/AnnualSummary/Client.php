<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\AI\AnnualSummary;

use Bitrix\AI\Context;
use Bitrix\AI\Engine;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

class Client
{
	public function send(RequestInterface $request): Result
	{
		$result = new Result();
		if ($request->getItems() === [])
		{
			return $result;
		}
		if (!Loader::includeModule('ai'))
		{
			return $result->addError(new Error('AI module is unavailable.', 'AI_UNAVAILABLE'));
		}
		$context = new Context('intranet', 'annual_summary_texts', 0);
		$context->setParameters(['jobIds' => $request->getJobIds()]);
		$engine = $this->createEngine($context);
		if ($engine === null)
		{
			return $result->addError(new Error('Annual summary AI engine is unavailable.', 'AI_ENGINE_UNAVAILABLE'));
		}
		$engine->setPayload(new Payload($request))
			->setParameters($request->getParameters())
			->setResponseJsonMode(true)
			->setHistoryState(false)
			->setCache(false)
			->onError(static function (Error $error) use ($result): void {
				$result->addError($error);
			})
			->completionsInQueue()
		;

		return $result;
	}

	protected function createEngine(Context $context): ?Engine
	{
		return Engine::getByCode('b24ai', $context, Engine::CATEGORIES['text']);
	}
}
