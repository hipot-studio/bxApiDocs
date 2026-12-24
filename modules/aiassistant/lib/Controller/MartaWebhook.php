<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Controller\Filter\RequestParametersFilter;
use Bitrix\AiAssistant\Core\Service\AiServiceCallback;
use Bitrix\AiAssistant\Core\Service\GenerationControlService;
use Bitrix\AiAssistant\Request\Service\Authentication\RequestSignerService;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\ActionFilter\Csrf;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\Response\AjaxJson;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Request;

class MartaWebhook extends Controller
{
	/**
	 * How long Marta waits before polling again. Required by the contract on the other side for every
	 * action, as a JSON number greater than zero - a missing or quoted value is read there as a
	 * malformed answer, which means "poll again in three seconds" instead of "stop the generation".
	 */
	private const POLL_AFTER_MS = 3000;

	protected function getDefaultPreFilters(): array
	{
		return [
			new HttpMethod([HttpMethod::METHOD_POST]),
			new RequestParametersFilter(),
			new CloseSession(),
		];
	}

	public function configureActions()
	{
		return [
			'success' => [
				'-prefilters' => [Csrf::class],
			],
			'error' => [
				'-prefilters' => [Csrf::class],
			],
			'command' => [
				'-prefilters' => [Csrf::class],
			],
			// The signature filter answers a refusal with an error envelope and no data key. Marta
			// cannot parse that, and an unparsable answer is a transient glitch on its side, so it
			// would keep polling until the turn ends. This action therefore verifies the signatures
			// itself and answers a refusal with a well-formed "terminal".
			'generationControl' => [
				'-prefilters' => [Csrf::class, RequestParametersFilter::class],
			],
		];
	}

	/**
	 * Control poll of a running BitrixGPT turn. Always answers HTTP 200 with a body Marta can parse:
	 * on production nginx rewrites the body of a non-200 response, so a status code cannot carry
	 * meaning here.
	 *
	 * @return array{action: string, pollAfterMs: int}
	 */
	public function generationControlAction(GenerationControlService $service): array
	{
		$action = $service->decide($this->getSignedUserId(), $this->getSignedContextId());

		return [
			'action' => $action->value,
			'pollAfterMs' => self::POLL_AFTER_MS,
		];
	}

	/** @internal protected only as a test seam (the control test hands the values over); not a stable override point. */
	protected function getSignedUserId(): ?string
	{
		$value = $this->getRequest()->getHeader(RequestSignerService::HEADER_NAME);

		return is_string($value) ? $value : null;
	}

	/** @internal protected only as a test seam (the control test hands the values over); not a stable override point. */
	protected function getSignedContextId(): ?string
	{
		$value = $this->getRequest()->getJsonList()->get('contextId');

		return is_string($value) ? $value : null;
	}

	public function successAction(AiServiceCallback $aiClient): ?HttpResponse
	{
		try
		{
			$this->saveBenchmarksSpecificData();
		}
		catch (\Throwable)
		{
			// its benchmarks problem
		}

		return $this->buildResponseWithStatus($aiClient->processSuccessCallback());
	}

	public function errorAction(AiServiceCallback $aiClient): ?HttpResponse
	{
		return $this->buildResponseWithStatus($aiClient->processErrorCallback());
	}

	public function commandAction(AiServiceCallback $aiClient): ?HttpResponse
	{
		return $this->buildResponseWithStatus($aiClient->processCommandCallback());
	}

	private function buildResponseWithStatus(int $statusCode): ?HttpResponse
	{
		return (new AjaxJson(null, $statusCode, $this->errorCollection))
			->setStatus($statusCode)
		;
	}

	private function saveBenchmarksSpecificData(): void
	{
		if (Option::get("aiassistant", "benchmarks_enabled", "N") !== 'Y')
		{
			return;
		}

		$request = Application::getInstance()->getContext()->getRequest()->getJsonList()->getValues();
		$traceId = $request['langfuse_trace_id'] ?? null;
		if (!empty($traceId))
		{
			Option::set("aiassistant", "benchmarks_marta_last_successful_callback_trace_id", $traceId);
		}
	}
}
