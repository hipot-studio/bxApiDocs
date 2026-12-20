<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Service\Catalog\Cabinet;

use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Engine\Response\Redirect;
use Bitrix\Main\HttpResponse;
use Bitrix\Vibecodeconnector\Infrastructure\Service\Catalog\OpenApp\OpenAppLayoutRenderer;
use Bitrix\Vibecodeconnector\Internal\Exception\CabinetTransitionException;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Cabinet\CabinetPayloadBuilder;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\VibecodeUrlProvider;
use Bitrix\Vibecodeconnector\Public\Service\AvailabilityService;
use Psr\Log\LoggerInterface;

final class CoworkDesktopTransitionService
{
	public const REFERRER_POLICY = 'strict-origin-when-cross-origin';
	public const CACHE_CONTROL = 'private, no-store';
	public const FRAME_OPTIONS = 'DENY';
	public const FRAME_ANCESTORS_POLICY = "frame-ancestors 'none'";

	private const LOGGER_ID = 'vibecodeconnector.cabinet.cowork_desktop';

	public function __construct(
		private readonly CabinetPayloadBuilder $payloadBuilder = new CabinetPayloadBuilder(),
		private readonly OpenAppLayoutRenderer $renderer = new OpenAppLayoutRenderer(),
		private readonly VibecodeUrlProvider $urlProvider = new VibecodeUrlProvider(),
		private readonly AvailabilityService $availabilityService = new AvailabilityService(),
		private ?LoggerInterface $logger = null,
	) {
	}

	public function renderResponse(int $userId): HttpResponse
	{
		if ($userId <= 0)
		{
			return $this->redirectToLogin();
		}

		try
		{
			if (!$this->availabilityService->isAllowedForUser($userId))
			{
				return $this->redirectToLogin();
			}

			$content = $this->renderer->renderTopLevelPage(
				$this->payloadBuilder->buildCoworkDesktop($userId),
				self::REFERRER_POLICY,
			);
		}
		catch (\Throwable $exception)
		{
			$this->getLogger()->error(
				"Host: {host}\nDate: {date}\nModule: vibecodeconnector\n"
				. "cowork-desktop entry fell back to the login page: {reason}\n{delimiter}\n",
				['reason' => $this->describeFailure($exception)],
			);

			return $this->redirectToLogin();
		}

		$response = new HttpResponse();
		$response->addHeader('Content-Type', 'text/html; charset=UTF-8');
		$response->setContent($content);

		return $this->withCommonHeaders($response);
	}

	private function redirectToLogin(): HttpResponse
	{
		return $this->withCommonHeaders(new Redirect($this->urlProvider->getCoworkDesktopLoginUrl(), true));
	}

	private function withCommonHeaders(HttpResponse $response): HttpResponse
	{
		$response->addHeader('Cache-Control', self::CACHE_CONTROL);
		$response->addHeader('Referrer-Policy', self::REFERRER_POLICY);
		$response->addHeader('X-Frame-Options', self::FRAME_OPTIONS);
		$response->addHeader('Content-Security-Policy', self::FRAME_ANCESTORS_POLICY);

		return $response;
	}

	private function getLogger(): LoggerInterface
	{
		return $this->logger ??= (new LoggerFactory())->createById(self::LOGGER_ID, isCheckEnabledFromRegistry: false);
	}

	private function describeFailure(\Throwable $exception): string
	{
		if ($exception instanceof CabinetTransitionException)
		{
			return $exception->getErrorCode();
		}

		return $exception::class . ' at ' . $exception->getFile() . ':' . $exception->getLine();
	}
}
