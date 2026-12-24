<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Facade\User;
use Bitrix\AiAssistant\Core\Dto\HintDto;
use Bitrix\AiAssistant\Core\Dto\HintHandlerDto;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\AiAssistant\Trigger\Enum\UserActionEnum;
use Bitrix\AiAssistant\Trigger\Service\ChangeStatusService;
use Bitrix\AiAssistant\Trigger\Service\RunnerService;
use Bitrix\AiAssistant\Widget\Service\HintService;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Validation\Engine\AutoWire\ValidationParameter;

class Marta extends Controller
{
	private const NAME_FOR_LOCK_HINT_HANDLER = 'aiassistant_hint_handler_for_user';

	/**
	 * Returns botId
	 *
	 * @param HintService $hintService
	 * @param AiBot $aiBot
	 * @return array
	 * @throws \Exception
	 */
	public function initAction(HintService $hintService, AiBot $aiBot): array
	{
		// check state and return hint info

		return [
			'botId' => $aiBot->getBotId(),
			'hint' => $hintService->retrieveHintFromSession((int)$this->getCurrentUser()?->getId()),
		];
	}

	public function showHintAction(
		HintDto $hintDto,
		HintService $hintService,
		AiBot $aiBot,
	): array
	{
		$hintService->showHint($hintDto);

		return [
			'botId' => $aiBot->getBotId(),
		];
	}

	public function hintHandlerAction(
		HintHandlerDto $hintHandlerDto,
		AiBot $aiBot,
		ChangeStatusService $changeStatusService,
	): array
	{
		$userId = (int)$this->getCurrentUser()?->getId();
		if (!Application::getConnection()->lock(static::NAME_FOR_LOCK_HINT_HANDLER . $userId))
		{
			return ['progressId' => null, 'chatId' => null];
		}

		$progressId = $changeStatusService->completedWithValidation(
			$userId,
			(int)$hintHandlerDto->triggerProgressId,
			UserActionEnum::Click
		);

		$chatId = null;
		if ($progressId !== null)
		{
			$chatId = $aiBot->onHintHandler($hintHandlerDto);
		}

		return ['progressId' => $progressId, 'chatId' => $chatId];
	}

	public function hintStartShowAction(
		HintHandlerDto $hintHandlerDto,
		ChangeStatusService $changeStatusService,
	): array
	{
		$userId = (int)$this->getCurrentUser()?->getId();
		$started = $changeStatusService->inProgressWithValidation(
			$userId,
			(int)$hintHandlerDto->triggerProgressId,
		);

		if ($started && $userId > 0)
		{
			\CUserOptions::SetOption(
				RunnerService::MODULE_NAME,
				RunnerService::USER_OPTION_LAST_TOOLTIP_SHOWN_AT,
				time(),
				false,
				$userId,
			);
		}

		return [];
	}

	public function hintEndShowAction(
		HintService $hintService,
		ChangeStatusService $changeStatusService,
		RunnerService $runnerService
	): array
	{
		$userId = (int)$this->getCurrentUser()?->getId();
		$id = $changeStatusService->completedWithValidation(
			(int)$this->getCurrentUser()?->getId(),
			(int)$this->request->get('triggerProgressId'),
			UserActionEnum::TimeEnd
		);

		if ($id)
		{
			$hintService->clear($userId, (int)$this->request->get('triggerProgressId'));

			if ($this->request->get('stateNotFree') === 'true')
			{
				if (!empty($userId))
				{
					return [
						'id' => $runnerService->initTriggerForUserWithValidation(
							$userId,
							$this->getUrlFromRequest(),
							...$this->getAnalyticsContextFromRequest(),
						)
					];
				}
			}
		}

		return [
			'id' => $id
		];
	}

	public function initTriggerAction(RunnerService $runnerService): array
	{
		$userId = (int)$this->getCurrentUser()?->getId();
		if (!empty($userId))
		{
			return [
				'id' => $runnerService->initTriggerForUserWithValidation(
					$userId,
					$this->getUrlFromRequest(),
					...$this->getAnalyticsContextFromRequest(),
				)
			];
		}

		return [];
	}

	public function initWelcomeTriggerAction(RunnerService $runnerService): array
	{
		$userId = (int)$this->getCurrentUser()?->getId();
		if ($userId <= 0)
		{
			return [];
		}

		return [
			'id' => $runnerService->initWelcomeTriggerForUser(
				$userId,
				$this->getUrlFromRequest(),
			),
		];
	}

	public function triggerCheckAction(RunnerService $runnerService): array
	{
		return [
			'id' => $runnerService->triggerCheckWithValidation(
				(int)$this->getCurrentUser()?->getId(),
				(int)$this->request->get('progressId'),
				$this->getUrlFromRequest()
			)
		];
	}

	public function getAutoWiredParameters(): array
	{
		return [
			new ValidationParameter(
				HintDto::class,
				function (): HintDto {
					$request = $this->getRequest();

					return HintDto::createFromRequest($request, User::getCurrentUserId());
				}
			),
			new ValidationParameter(
				HintHandlerDto::class,
				function (): HintHandlerDto {
					$request = $this->getRequest();

					return HintHandlerDto::createFromRequest($request, User::getCurrentUserId());
				}
			),
		];
	}

	private function getUrlFromRequest(): string
	{
		$url = $this->request->get('url');

		if (empty($url) || !is_string($url))
		{
			return '/';
		}

		return $url;
	}

	private function getAnalyticsContextFromRequest(): array
	{
		// String keys make the `...` spread unpack as named args (order-independent mapping).
		return [
			'section' => $this->sanitizeAnalyticsContextValue($this->request->get('section')),
			'subSection' => $this->sanitizeAnalyticsContextValue($this->request->get('subSection')),
		];
	}

	/**
	 * Bounds a client-provided analytics dimension to a safe length/charset so this REST endpoint
	 * cannot pollute server-side analytics with arbitrary strings; falls back to 'unknown'.
	 */
	private function sanitizeAnalyticsContextValue(mixed $value): string
	{
		if (!is_string($value) || $value === '')
		{
			return 'unknown';
		}

		if (mb_strlen($value) > 64 || preg_match('/[^a-z0-9_-]/i', $value) === 1)
		{
			return 'unknown';
		}

		return $value;
	}
}
