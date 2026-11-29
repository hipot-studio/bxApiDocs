<?php

namespace Bitrix\Sign\Service\Api\Document;

use Bitrix\Main;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\Api\Document\FilledFile\BuildOutcome;
use Bitrix\Sign\Item\Api\Document\FilledFile\BuildRequest;
use Bitrix\Sign\Item\Api\Document\FilledFile\BuildResponse;
use Bitrix\Sign\Service;
use Bitrix\Sign\Type;

/**
 * Client of the `document.filledfile.*` routes: the service builds a filled but unsigned copy of a
 * document for one member and hands it out by a link that lives as long as the file itself. Building
 * and downloading therefore belong to one call, and the answer carries the content.
 */
class FilledFileService
{
	/**
	 * The service knows no such route, so its version is older than the portal one.
	 */
	private const UNKNOWN_ACTION_ERROR_CODE = 'unknown_action';

	/**
	 * A code outside the list is retryable on purpose, the way the service itself treats an unknown
	 * build failure: a needless repeat costs less than refusing a document that is actually fine.
	 */
	private const TERMINAL_ERROR_CODES = [
		'FILLED_FILE_BUILD_FAILED',
		Main\Engine\ActionFilter\Authentication::ERROR_INVALID_AUTHENTICATION,
	];

	private const DOWNLOAD_FAILED_ERROR_CODE = 'FILLED_FILE_DOWNLOAD_FAILED';
	private const PUBLIC_ERROR_CODES = [
		...self::TERMINAL_ERROR_CODES,
		self::UNKNOWN_ACTION_ERROR_CODE,
		'FILLED_FILE_BUILD_RETRYABLE',
		Type\Api\TransportErrorCode::CLIENT_CONNECTION_ERROR->value,
		Type\Api\TransportErrorCode::INCORRECT_JSON->value,
		Type\Api\TransportErrorCode::INCORRECT_DATA->value,
	];

	/** Seconds to wait for the connection: `setTimeout()` of the http client covers nothing else. */
	private const DOWNLOAD_TIMEOUT = 30;

	/**
	 * Seconds the answer may be silent for, and the only bound on how long a call of this client takes.
	 * The build answers when the copy is rendered and the download hands out a file of megabytes, so both
	 * of them are silent while the service works; a ceiling of one interval of the queue of the hand-out
	 * keeps a single copy from outliving the pass that asked for it.
	 *
	 * The queue counts the waiting term of an operation on a copy of nine seconds
	 * (HandOutQueueService::COPY_TIME_ENVELOPE_SECONDS) - this is the hard ceiling, not that envelope,
	 * and a copy between the two is logged by the step of the position.
	 */
	public const READ_TIMEOUT = 60;

	/**
	 * A hop of the infrastructure is possible, a chain of them is not: the address is answered by the
	 * service and every hop of it is checked for a private address anew.
	 */
	private const DOWNLOAD_MAX_REDIRECTS = 2;

	/**
	 * The copy is held in memory whole, so the answer has a ceiling. Twice the largest document the
	 * portal accepts by default: a copy built out of one may grow while it is being converted.
	 */
	private const DOWNLOAD_MAX_BYTES = 100 * 1024 * 1024;

	public function __construct(
		private readonly Service\ApiService $api,
	)
	{
	}

	public function build(BuildRequest $request): BuildResponse
	{
		$validation = $this->validateRequest($request);
		if (!$validation->isSuccess())
		{
			// an unaddressable pair is not fixed by a repeat
			return BuildResponse::createFailure(BuildOutcome::TERMINAL_FAILURE, $validation->getErrors());
		}

		$result = $this->api->post(
			'v1/document.filledfile.build/'
				. rawurlencode($request->documentUid) . '/'
				. rawurlencode($request->memberUid) . '/'
			,
			['unresolvedPlaceholderFiller' => $request->unresolvedPlaceholderFiller],
		);
		if (!$result->isSuccess())
		{
			$errors = $result->getErrors();
			$outcome = $this->classifyFailure($errors);
			Service\Container::instance()->getLogger('HandOut')->error(
				'sign hand-out filled file build refused: documentUid={documentUid}, memberUid={memberUid}, errors={errors}',
				[
					'documentUid' => $request->documentUid,
					'memberUid' => $request->memberUid,
					'errors' => implode('; ', array_map(static fn(Main\Error $error): string => $error->getMessage(), $errors)),
				],
			);

			return BuildResponse::createFailure($outcome, array_map(
				static function (Main\Error $error): Main\Error {
					$code = (string)$error->getCode();
					$publicCode = in_array($code, self::PUBLIC_ERROR_CODES, true) ? $code : 'FILLED_FILE_BUILD_RETRYABLE';

					return new Main\Error($publicCode, $publicCode);
				},
				$errors,
			));
		}

		$url = $this->extractFileUrl($result->getData());
		if ($url === null)
		{
			return BuildResponse::createFailure(
				BuildOutcome::RETRYABLE_FAILURE,
				[
					new Main\Error(
						'Response: no download link for the built file',
						Type\Api\TransportErrorCode::INCORRECT_DATA->value,
					),
				],
			);
		}

		return $this->download($url);
	}

	private function validateRequest(BuildRequest $request): Main\Result
	{
		$result = new Main\Result();
		if ($request->documentUid === '')
		{
			$result->addError(new Main\Error('Request: field `documentUid` is empty'));
		}

		if ($request->memberUid === '')
		{
			$result->addError(new Main\Error('Request: field `memberUid` is empty'));
		}

		return $result;
	}

	/**
	 * @param Main\Error[] $errors
	 */
	private function classifyFailure(array $errors): BuildOutcome
	{
		$codes = array_map(static fn(Main\Error $error): string => (string)$error->getCode(), $errors);

		if (in_array(self::UNKNOWN_ACTION_ERROR_CODE, $codes, true))
		{
			return BuildOutcome::ROUTE_MISSING;
		}

		if (array_intersect(self::TERMINAL_ERROR_CODES, $codes))
		{
			return BuildOutcome::TERMINAL_FAILURE;
		}

		return BuildOutcome::RETRYABLE_FAILURE;
	}

	private function extractFileUrl(array $data): ?string
	{
		if (!($data['ready'] ?? false))
		{
			return null;
		}

		$url = (string)($data['file']['url'] ?? '');

		return $url === '' ? null : $url;
	}

	/**
	 * The link carries its own token, so the client headers do not go with it.
	 */
	private function download(string $url): BuildResponse
	{
		if (!$this->isHttpUrl($url))
		{
			return BuildResponse::createFailure(
				BuildOutcome::TERMINAL_FAILURE,
				[new Main\Error('Response: download link is not an http link', self::DOWNLOAD_FAILED_ERROR_CODE)],
			);
		}

		$http = $this->createHttpClient();
		$content = $http->get($url);
		if (!is_string($content) || $content === '' || $http->getStatus() !== 200)
		{
			// the built file is temporary, so a repeat builds it anew instead of downloading again
			return BuildResponse::createFailure(
				BuildOutcome::RETRYABLE_FAILURE,
				[new Main\Error('Failed to download the built file', self::DOWNLOAD_FAILED_ERROR_CODE)],
			);
		}

		return BuildResponse::createSuccess(new Item\Fs\FileContent($content));
	}

	private function isHttpUrl(string $url): bool
	{
		$scheme = mb_strtolower((string)parse_url($url, PHP_URL_SCHEME));

		return $scheme === 'http' || $scheme === 'https';
	}

	protected function createHttpClient(): Main\Web\HttpClient
	{
		$http = (new Main\Web\HttpClient())
			->setTimeout(self::DOWNLOAD_TIMEOUT)
			->setStreamTimeout(self::READ_TIMEOUT)
			->setRedirect(true, self::DOWNLOAD_MAX_REDIRECTS)
			->setBodyLengthMax(self::DOWNLOAD_MAX_BYTES)
		;

		if (!self::isPrivateNetworkAllowed())
		{
			$http->setPrivateIp(false);
		}

		return $http;
	}

	/**
	 * A contour of its own points the portal at a service of its own, and that address is a private one.
	 * The switch is the one the modules of the service side already stand on, so a contour that works
	 * today keeps working; everywhere else the address of the answer may not lead inside the network.
	 */
	private static function isPrivateNetworkAllowed(): bool
	{
		return defined('BX_SIGN_ALLOW_PRIVATE_NETWORK') && constant('BX_SIGN_ALLOW_PRIVATE_NETWORK') === true;
	}
}
