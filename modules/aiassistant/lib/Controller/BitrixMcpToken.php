<?php

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Controller\Filter\BitrixMcpFeatureFilter;
use Bitrix\AiAssistant\Controller\Filter\BitrixMcpSettingFilter;
use Bitrix\AiAssistant\Controller\Filter\RemoteMcpSubscriptionFilter;
use Bitrix\AiAssistant\Definition\ToolSet\ProductGroupCatalog;
use Bitrix\AiAssistant\McpToken\Exception\McpTokenException;
use Bitrix\AiAssistant\McpToken\Exception\ValidationException;
use Bitrix\AiAssistant\McpToken\Service\McpEntryPointAccess;
use Bitrix\AiAssistant\McpToken\Service\TokenService;
use Bitrix\AiAssistant\Service\McpTokenIssueService;
use Bitrix\AiAssistant\Service\McpTokenRevokeService;
use Bitrix\Bitrix24\Integration\Network\ProfileTransportFactory;
use Bitrix\Intranet\ActionFilter\IntranetUser;
use Bitrix\Main\Context;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\JsonController;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Error;
use Bitrix\Main\Response;

class BitrixMcpToken extends JsonController
{
	private const REVOKE_ACTION = 'revoke';
	private const BOX_FORBIDDEN_CODE = 'MCP_TOKEN_FORBIDDEN';
	private const BOX_NOT_FOUND_CODE = 'MCP_TOKEN_NOT_FOUND';

	/**
	 * Reasons both installations refuse for: the box branch answers them with the message key and
	 * the code the cloud service already reports, so one form shows one text. Every other box code
	 * keeps its own message, taken from the lang file of the box controller.
	 */
	private const BOX_CLOUD_ERRORS = [
		self::BOX_FORBIDDEN_CODE => ['AIASSISTANT_MCP_TOKEN_ACCESS_DENIED', 403],
		self::BOX_NOT_FOUND_CODE => [
			'AIASSISTANT_MCP_TOKEN_CONNECTION_NOT_AVAILABLE',
			McpTokenRevokeService::CONNECTION_NOT_AVAILABLE_ERROR_CODE,
		],
		McpTokenRevokeService::REVOKE_FAILED_ERROR_CODE => [
			'AIASSISTANT_MCP_TOKEN_REVOKE_FAILED',
			McpTokenRevokeService::REVOKE_FAILED_ERROR_CODE,
		],
		ValidationException::TITLE_REQUIRED => ['AIASSISTANT_MCP_TOKEN_TITLE_REQUIRED', 422],
		ValidationException::TITLE_TOO_LONG => ['AIASSISTANT_MCP_TOKEN_TITLE_TOO_LONG', 422],
		ValidationException::INVALID_TTL => ['AIASSISTANT_MCP_TOKEN_INVALID_TTL', 422],
		ValidationException::SCOPES_REQUIRED => ['AIASSISTANT_MCP_TOKEN_SCOPES_REQUIRED', 422],
		ValidationException::INVALID_SCOPE => ['AIASSISTANT_MCP_TOKEN_INVALID_SCOPE', 422],
	];

	private ?McpTokenIssueService $issueService = null;
	private ?McpTokenRevokeService $revokeService = null;

	/**
	 * @return array
	 */
	public function getDefaultPreFilters(): array
	{
		// The installation picks the gate set before any cloud flag: a box has no tariff, no
		// marketplace subscription and no cloud region policy to answer, and its own admission is
		// checked inside the action by McpEntryPointAccess.
		$filters = $this->isBox()
			? [
				new ActionFilter\Authentication(),
				new ActionFilter\Csrf(),
			]
			: [
				new BitrixMcpFeatureFilter(),
				new BitrixMcpSettingFilter(),
				new RemoteMcpSubscriptionFilter(),
				new ActionFilter\Authentication(),
				new ActionFilter\Csrf(),
			];

		if (Loader::includeModule('intranet'))
		{
			$filters[] = new IntranetUser();
		}

		return $filters;
	}

	public function configureActions(): array
	{
		return [
			'get' => [
				// The scoped form only explains access; the legacy get can still issue a token.
				'-prefilters' => Feature::getInstance()->isMcpTokenScopesEnabled()
					? [RemoteMcpSubscriptionFilter::class]
					: [],
			],
			'issue' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
				],
			],
			self::REVOKE_ACTION => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
				],
				// Stopping the issue does not forbid closing a connection that is already issued, so
				// the internal server setting and the subscription do not gate this action.
				'-prefilters' => [
					BitrixMcpSettingFilter::class,
					RemoteMcpSubscriptionFilter::class,
				],
			],
		];
	}

	/**
	 * The state of the issue form. On a box it is built locally (DTO-01); in the cloud it stays the
	 * previous answer - the scoped form, its refusal, or the legacy static code.
	 * @return array
	 */
	public function getAction(CurrentUser $currentUser): array
	{
		if ($this->isBox())
		{
			return $this->boxAdmitted((int)$currentUser->getId())
				? $this->boxResponse(null)
				: [];
		}

		$userId = $currentUser->getId();
		if ($userId <= 0)
		{
			$this->addError(new Error(Loc::getMessage('AIASSISTANT_MCP_APP_CODE_ACCESS_DENIED')));

			return [];
		}
		if (Feature::getInstance()->isMcpTokenScopesEnabled())
		{
			$result = $this->getIssueService()->get($userId);
			if ($result->isSuccess())
			{
				$error = (new RemoteMcpSubscriptionFilter())->getRefusalError();
				$result->setData($result->getData() + ['issueError' => $error?->jsonSerialize()]);
			}

			return $this->buildServiceResponse($result);
		}
		if (Feature::getInstance()->isMcpTokenManagementEnabled())
		{
			// The scopes flag is off, so the issue is stopped; the network readiness stays on. The
			// legacy form must not hand out a token replacing the independent connections either.
			// Viewing and revoking are not affected by this refusal.
			$this->addError(new Error(Loc::getMessage('AIASSISTANT_MCP_APP_CODE_ACCESS_DENIED'), 403));

			return [];
		}

		$token = $this->generateToken();

		if ($token)
		{
			return ['token' => $token];
		}

		return [];
	}

	public function issueAction(
		CurrentUser $currentUser,
		string $title,
		int $days,
		array $scopes,
	): array
	{
		if ($this->isBox())
		{
			return $this->boxIssue((int)$currentUser->getId(), $title, $days, $scopes);
		}

		$userId = $currentUser->getId();
		if ($userId <= 0)
		{
			$this->addError(new Error(Loc::getMessage('AIASSISTANT_MCP_APP_CODE_ACCESS_DENIED'), 401));

			return [];
		}
		if (!Feature::getInstance()->isMcpTokenScopesEnabled())
		{
			$this->addError(new Error(Loc::getMessage('AIASSISTANT_MCP_APP_CODE_ACCESS_DENIED'), 403));

			return [];
		}

		return $this->buildServiceResponse(
			$this->getIssueService()->issue($userId, $title, $days, $scopes),
		);
	}

	public function revokeAction(CurrentUser $currentUser, int $id): array
	{
		$userId = (int)$currentUser->getId();
		if ($userId <= 0)
		{
			$this->setResponseStatus(401);
			$this->addError(new Error(Loc::getMessage('AIASSISTANT_MCP_APP_CODE_ACCESS_DENIED'), 401));

			return [];
		}

		// The fork is taken before every cloud gate below.
		if ($this->isBox())
		{
			return $this->boxRevoke($id, $userId);
		}

		if (!Feature::getInstance()->isMcpTokenManagementEnabled())
		{
			// Until the network is confirmed ready the action does not exist for the client, and a
			// direct call to it is refused before anything is read or written.
			$this->setResponseStatus(403);
			$this->addError(new Error(Loc::getMessage('AIASSISTANT_MCP_APP_CODE_ACCESS_DENIED'), 403));

			return [];
		}

		$result = $this->getRevokeService()->revoke($id, $userId, $this->isPortalAdmin($userId));
		if ($this->hasError($result, McpTokenRevokeService::CONNECTION_NOT_AVAILABLE_ERROR_CODE))
		{
			// The status and the error code are separate parts of the contract: the client keys the
			// branch on the code, the transport level answer stays 403.
			$this->setResponseStatus(403);
		}

		return $this->buildServiceResponse($result);
	}

	/**
	 * The prefilters all run on one event and each writes its own status, so the intranet refusal
	 * overwrites the 401 of the authentication one. API-01 answers an unauthenticated close with
	 * 401, and this is the last place the controller can set it.
	 */
	public function finalizeResponse(Response $response)
	{
		parent::finalizeResponse($response);

		if (!($response instanceof HttpResponse) || $this->currentActionName() !== self::REVOKE_ACTION)
		{
			return;
		}

		foreach ($this->getErrors() as $error)
		{
			if ($error->getCode() === ActionFilter\Authentication::ERROR_INVALID_AUTHENTICATION)
			{
				$response->setStatus(401);

				return;
			}
		}
	}

	/**
	 * The box issues locally: no network call, no cloud tariff and no cloud audience of issuers -
	 * only the portal employee admission the box already owns.
	 */
	private function boxIssue(int $userId, string $title, int $days, array $scopes): array
	{
		if (!$this->boxAdmitted($userId))
		{
			return [];
		}

		try
		{
			$issued = $this->createTokenService()->issue($userId, $title, $days, $scopes);
		}
		catch (McpTokenException $exception)
		{
			$this->addBoxError($exception->getErrorCode());

			return [];
		}

		// The body carries the secret: no cache on the way may keep a copy of it.
		Context::getCurrent()->getResponse()->addHeader('Cache-Control', 'no-store');

		return $this->boxResponse($issued->token);
	}

	/** Neither the server switch nor the connections flag reaches the close (ALG-04). */
	private function boxRevoke(int $id, int $userId): array
	{
		$result = $this->createTokenService()->revoke($id, $userId);

		if ($result->isSuccess() && !($result->getData()['alreadyRevoked'] ?? false))
		{
			return ['revoked' => true];
		}

		if (!$result->isSuccess() && !$this->hasError($result, self::BOX_NOT_FOUND_CODE))
		{
			// A storage failure is repeatable, so it keeps the ordinary status the cloud gives it.
			$this->addBoxError(McpTokenRevokeService::REVOKE_FAILED_ERROR_CODE);

			return [];
		}

		// A foreign, a missing and an already closed row are one answer, status included (API-02).
		$this->setResponseStatus(403);
		$this->addBoxError(self::BOX_NOT_FOUND_CODE);

		return [];
	}

	/**
	 * Both the form state and the issue itself are the issue point, so both take the issue gate: with
	 * the connections flag off the form is not offered and a direct call is refused (ALG-04). Closing
	 * a connection lives in another action and is not gated here.
	 */
	private function boxAdmitted(int $userId): bool
	{
		if ((new McpEntryPointAccess())->canIssueLocalTokens($userId))
		{
			return true;
		}

		$this->addBoxError(self::BOX_FORBIDDEN_CODE);

		return false;
	}

	/**
	 * DTO-01. The connection is always null on a box: connections are independent there, so the form
	 * is never offered a previous one to replace.
	 */
	private function boxResponse(?string $token): array
	{
		return [
			'token' => $token,
			'connection' => null,
			'availableScopes' => $this->boxScopes(),
			'ttlOptions' => McpTokenIssueService::TTL_OPTIONS,
			'defaultDays' => McpTokenIssueService::DEFAULT_DAYS,
		];
	}

	/**
	 * Titles and descriptions come from the cloud service, the composition from the box catalog.
	 * BI availability in the cloud is its constructor option; on a box the group exists exactly when
	 * an installed tool set is published under it, so the check is handed to the service instead of
	 * letting it look for a constructor that is not there.
	 */
	private function boxScopes(): array
	{
		$boxGroups = $this->createGroupCatalog()->boxGroups();
		$scopes = (new McpTokenIssueService(
			biAvailabilityCheck: static fn(): bool => isset($boxGroups['mcp.bi']),
		))->getAvailableScopes();

		return array_values(array_filter(
			$scopes,
			static fn(array $scope): bool => isset($boxGroups[$scope['code']]),
		));
	}

	/**
	 * The code and the message travel in the body, as they do in the cloud; the box branch sets no
	 * HTTP status of its own.
	 */
	private function addBoxError(string $code): void
	{
		// None of these lang files belongs to this controller, and the box one has no class left, so
		// all three are loaded by path: without them the form would show an empty error.
		$moduleRoot = dirname(__DIR__, 2);
		Loc::loadMessages($moduleRoot . '/lib/Service/McpTokenIssueService.php');
		Loc::loadMessages($moduleRoot . '/lib/Service/McpTokenRevokeService.php');
		Loc::loadMessages($moduleRoot . '/lib/Controller/McpToken.php');

		[$messageKey, $errorCode] = self::BOX_CLOUD_ERRORS[$code]
			?? ['AIASSISTANT_MCP_TOKEN_ERROR_' . $code, $code];

		// The limit phrase states the number through a placeholder, substituted from the constant
		// that enforces it. A phrase without the placeholder is left untouched.
		$this->addError(new Error(
			(string)Loc::getMessage($messageKey, ['#LIMIT#' => (string)TokenService::MAX_ACTIVE_TOKENS]),
			$errorCode,
		));
	}

	protected function isBox(): bool
	{
		return !ModuleManager::isModuleInstalled('bitrix24');
	}

	protected function createTokenService(): TokenService
	{
		return new TokenService();
	}

	protected function createGroupCatalog(): ProductGroupCatalog
	{
		return ProductGroupCatalog::createDefault();
	}

	private function currentActionName(): ?string
	{
		try
		{
			return $this->getCurrentAction()->getName();
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function setResponseStatus(int $status): void
	{
		Context::getCurrent()->getResponse()->setStatus($status);
	}

	private function hasError(\Bitrix\Main\Result $result, string $code): bool
	{
		foreach ($result->getErrors() as $error)
		{
			if ($error->getCode() === $code)
			{
				return true;
			}
		}

		return false;
	}

	private function isPortalAdmin(int $userId): bool
	{
		if (Loader::includeModule('bitrix24'))
		{
			return \CBitrix24::isPortalAdmin($userId);
		}

		return $this->getCurrentUser()?->isAdmin() ?? false;
	}

	/**
	 * Generates a random secure token.
	 */
	private function generateToken(): ?string
	{
		Loader::requireModule('bitrix24');

		$factory = new ProfileTransportFactory();
		$transport = $factory->getTransport();

		if (!$transport)
		{
			$error = Loc::getMessage('AIASSISTANT_MCP_APP_CODE_GENERATION_ERROR_UNKNOWN');
			$this->addError(new Error($error));

			return null;
		}

		$response = $transport->call(
			"mcp.token.generate",
			[
				"ttl" => 10 * 86_400, // 10 days
			],
		);

		if (isset($response['result']['access_token']))
		{
			$accessToken = $response['result']['access_token'];
		}
		elseif (isset($response['error']))
		{
			$error = $response['error_description'] ?: $response['error'];
		}
		else
		{
			$error = Loc::getMessage('AIASSISTANT_MCP_APP_CODE_GENERATION_ERROR_UNKNOWN');
		}

		if (isset($accessToken))
		{
			return $accessToken;
		}

		$this->addError(new Error($error));

		return null;
	}

	private function getIssueService(): McpTokenIssueService
	{
		return $this->issueService ??= new McpTokenIssueService();
	}

	protected function getRevokeService(): McpTokenRevokeService
	{
		return $this->revokeService ??= new McpTokenRevokeService();
	}

	private function buildServiceResponse(\Bitrix\Main\Result $result): array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return [];
		}

		return $result->getData();
	}
}
